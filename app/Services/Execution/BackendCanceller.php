<?php

namespace App\Services\Execution;

use App\Enums\DbDriver;
use App\Models\Connection;
use App\Services\Connections\DynamicConnectionFactory;
use Illuminate\Container\Container;
use Illuminate\Database\Connection as DatabaseConnection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

use function Illuminate\Support\php_binary;

/**
 * Stops a statement that is running on a target database.
 *
 * Two halves: identify() reads the id (and a start stamp) of the session a
 * run executes on, and cancel() signals that session from a second,
 * short-lived connection (the run's own session is busy and cannot be asked
 * anything).
 *
 *  - pgsql:          pg_cancel_backend(pid)  cancels the statement, the session stays
 *  - pgsql on CockroachDB (detected through version()): it has no
 *                    pg_cancel_backend; CANCEL QUERIES names the statements of
 *                    the session by its session_id (kept in the stamp as
 *                    "crdb:<32 hex>"), and the session stays. YugabyteDB
 *                    speaks the PostgreSQL protocol and functions, so it takes
 *                    the plain pgsql path.
 *  - mysql/mariadb:  KILL QUERY pid          aborts the statement, the session stays
 *  - sqlsrv:         KILL spid               ends the session; its open transaction rolls back
 *  - sqlite:         not supported (in-process, no second session to signal)
 *
 * Servers reuse session ids (SQL Server hands out the lowest free SPID at
 * once), so an id alone can end up naming somebody else's session by the time
 * the signal arrives. pgsql and sqlsrv therefore also record when the session
 * started, and the signal goes out in one statement that checks that stamp
 * first. MySQL / MariaDB connection ids only grow, so they need no stamp. If
 * the stamp cannot be read, SQL Server (where KILL ends a whole session) is not
 * signalled at all; pgsql falls back to the plain cancel, which only interrupts
 * a statement.
 *
 * Signalling only works for sessions of the same database user (or a user
 * with the server's signalling privilege). A run that used the read-only
 * identity is signalled with it first, then with the main identity; any other
 * run only with the main identity.
 * Nothing here throws: a stop that could not be delivered returns false.
 *
 * cancel() is called from web requests, where no alarm can end a wait, and
 * neither pdo_pgsql nor mysqlnd bounds the wait for a server that accepts and
 * never answers. So the signal to a database server is sent by a short-lived
 * PHP process (runSignalProcess()) that is killed after SIGNAL_TIMEOUT_SECONDS.
 * It gets the control connection's settings, password included, on its standard
 * input, never on the command line or in its environment. Where PHP may not
 * start processes (proc_open disabled) the signal is sent from this one.
 *
 * The migration reaper (ADR-031) also uses three read-or-end calls on the same
 * control connection, all of them answering "could not tell" (null / false)
 * instead of throwing: sessionExists() (is that very session still there),
 * terminate() (pgsql only: end the session, which rolls its transaction back)
 * and transactionStatus() (pgsql only: what became of a transaction, from its
 * id). They only read the target's catalog and end a session; they never write.
 *
 * The blocklist in app/Services/Sql keeps user SQL from calling
 * pg_cancel_backend / KILL; this class is the application's own use of them.
 */
class BackendCanceller
{
    /** Seconds the signal to a server may take, connecting included, before the target is given up on. */
    public const SIGNAL_TIMEOUT_SECONDS = 8;

    /** Drivers that wait for a server, and so are signalled from a process that can be killed. */
    private const SERVER_DRIVERS = ['pgsql', 'mysql', 'mariadb', 'sqlsrv'];

    /** Exit codes of the signalling process; any other one is a failure too. */
    private const SIGNAL_DELIVERED = 0;

    private const SIGNAL_REFUSED = 10;

    private const SIGNAL_FAILED = 11;

    private const SIGNAL_SCRIPT = 'require $argv[1]; exit(\App\Services\Execution\BackendCanceller::runSignalProcess((string) stream_get_contents(STDIN)));';

    /** What a SQL Server login_time stamp looks like (CONVERT style 121 of a datetime: milliseconds at most); anything else is never put into SQL. */
    private const SQLSRV_STAMP = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d{1,3})?$/';

    /** The stamp identify() records for a CockroachDB session: its session_id, 32 hex digits, behind a marker no PostgreSQL timestamp can have. */
    private const COCKROACH_STAMP = '/^crdb:([0-9a-f]{32})$/';

    /** What pg_xact_status() / txid_status() answer; null from transactionStatus() means the target could not be asked. */
    public const XACT_COMMITTED = 'committed';

    public const XACT_ABORTED = 'aborted';

    public const XACT_IN_PROGRESS = 'in progress';

    /** The server no longer knows the transaction (it answered NULL). */
    public const XACT_UNKNOWN = 'unknown';

    /** PostgreSQL 13 added pg_xact_status(xid8); before that only txid_status(bigint) exists. */
    private const PG_XACT_STATUS_MIN_VERSION = 130000;

    public function __construct(private DynamicConnectionFactory $factory) {}

    public function supports(DbDriver $driver): bool
    {
        return $driver !== DbDriver::Sqlite;
    }

    /**
     * The target's id for the session behind $db plus its start stamp, or null
     * when the driver has none or it cannot be read. Read through the raw PDO,
     * outside Laravel's query logging and reconnect logic: it must describe the
     * very session the next statement runs on, and a failure must never fail
     * the run.
     *
     * @return array{pid: int, token: string|null}|null
     */
    public function identify(DatabaseConnection $db, DbDriver $driver): ?array
    {
        $sql = match ($driver) {
            DbDriver::Pgsql => 'SELECT pg_backend_pid(), (SELECT backend_start::text FROM pg_stat_activity WHERE pid = pg_backend_pid()), version()',
            DbDriver::Mysql, DbDriver::Mariadb => 'SELECT CONNECTION_ID()',
            DbDriver::Sqlsrv => 'SELECT @@SPID, (SELECT CONVERT(varchar(30), login_time, 121) FROM sys.dm_exec_sessions WHERE session_id = @@SPID)',
            DbDriver::Sqlite => null,
        };

        if ($sql === null) {
            return null;
        }

        try {
            $statement = $db->getPdo()->query($sql);

            if ($statement === false) {
                return null;
            }

            $row = $statement->fetch(PDO::FETCH_NUM);
            // An unbuffered MySQL connection takes no new statement until this one is closed.
            $statement->closeCursor();

            if (! is_array($row) || ! is_numeric($row[0] ?? null) || (int) $row[0] < 1) {
                return null;
            }

            $token = isset($row[1]) && is_string($row[1]) && $row[1] !== '' ? $row[1] : null;

            if ($driver === DbDriver::Pgsql && is_string($row[2] ?? null) && str_starts_with($row[2], 'CockroachDB')) {
                $token = $this->cockroachStamp($db);
            }

            return ['pid' => (int) $row[0], 'token' => $token];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The stamp of a CockroachDB session: its session_id. pg_backend_pid() is
     * only a number derived from it and names nothing a CANCEL can take, and
     * pg_stat_activity is empty there. Null when it cannot be read; the run is
     * then simply not stoppable by the user.
     */
    private function cockroachStamp(DatabaseConnection $db): ?string
    {
        $statement = $db->getPdo()->query('SHOW session_id');

        if ($statement === false) {
            return null;
        }

        $id = $statement->fetchColumn();
        $statement->closeCursor();

        return is_string($id) && preg_match('/^[0-9a-f]{32}$/', $id) === 1 ? 'crdb:'.$id : null;
    }

    /**
     * Ask the target to stop the statement running on session $pid.
     *
     * @param  string|null  $token  the start stamp identify() returned for that session
     * @param  bool  $asReader  the run used the read-only identity, so try it first
     * @return bool true when the target accepted the signal for that very session; false when it could not be delivered, a target that did not answer in time included
     */
    public function cancel(Connection $connection, int $pid, ?string $token = null, bool $asReader = false): bool
    {
        $driver = $connection->driver;

        if ($pid < 1 || ! $this->supports($driver)) {
            return false;
        }

        $identities = $asReader && $connection->hasReadCredentials() ? [true, false] : [false];

        foreach ($identities as $readIdentity) {
            $name = null;

            try {
                $name = $this->factory->configureControl($connection, $readIdentity);

                if ($this->deliver($name, $driver, $pid, $token, ['connection_id' => $connection->id, 'read_identity' => $readIdentity])) {
                    return true;
                }
            } catch (ProcessTimedOutException) {
                Log::warning('The target did not answer in time; the signal to stop a statement is given up on.', [
                    'connection_id' => $connection->id,
                    'read_identity' => $readIdentity,
                    'seconds' => self::SIGNAL_TIMEOUT_SECONDS,
                ]);

                // A target that does not answer one identity does not answer the other.
                break;
            } catch (Throwable $e) {
                // Class and code only: the message can quote host or user names.
                Log::warning('Could not signal the target session to stop a statement.', [
                    'connection_id' => $connection->id,
                    'read_identity' => $readIdentity,
                    'exception' => $e::class,
                    'code' => (string) ($e->getPrevious()?->getCode() ?? $e->getCode()),
                ]);
            } finally {
                if ($name !== null) {
                    DB::purge($name);
                    config(["database.connections.{$name}" => null]);
                }
            }
        }

        return false;
    }

    /**
     * Whether session $pid (the very one, by its start stamp) is still on the
     * target: true, false, or null when that cannot be told (unreachable target,
     * a driver without support, CockroachDB, a session the login may not see).
     */
    public function sessionExists(Connection $connection, int $pid, ?string $token = null): ?bool
    {
        $driver = $connection->driver;

        if ($pid < 1 || ! in_array($driver, [DbDriver::Pgsql, DbDriver::Mysql, DbDriver::Mariadb], true)) {
            return null;
        }

        if ($driver === DbDriver::Pgsql && $token !== null && preg_match(self::COCKROACH_STAMP, $token) === 1) {
            return null;
        }

        $answer = $this->withControl($connection, function (DatabaseConnection $db) use ($driver, $pid, $token): ?bool {
            if ($driver === DbDriver::Pgsql) {
                $row = $db->selectOne(
                    'SELECT (backend_start IS NULL) AS hidden, (backend_start = CAST(? AS timestamptz)) AS same FROM pg_stat_activity WHERE pid = ?',
                    [$token, $pid],
                );

                if ($row === null) {
                    return false;
                }

                // A row of another role shows no start stamp: nothing can be said about it.
                if ($this->isTrue($row->hidden)) {
                    return null;
                }

                return $token === null ? true : $this->isTrue($row->same);
            }

            return (int) $db->scalar('SELECT COUNT(*) FROM information_schema.processlist WHERE id = ?', [$pid]) > 0;
        });

        return is_bool($answer) ? $answer : null;
    }

    /**
     * Ends session $pid on a PostgreSQL target. Unlike cancel() this drops the
     * connection, so an open transaction can no longer be committed from any
     * client. Only with the start stamp: without it the number could name
     * somebody else's session by now.
     *
     * @return bool true when the server accepted the termination of that very session
     */
    public function terminate(Connection $connection, int $pid, ?string $token): bool
    {
        if ($pid < 1 || $connection->driver !== DbDriver::Pgsql || $token === null || preg_match(self::COCKROACH_STAMP, $token) === 1) {
            return false;
        }

        return $this->withControl($connection, fn (DatabaseConnection $db): bool => (bool) $db->scalar(
            'SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE pid = ? AND backend_start = CAST(? AS timestamptz)',
            [$pid, $token],
        )) === true;
    }

    /**
     * What became of the transaction with id $xid on a PostgreSQL target
     * (pg_xact_status, or txid_status before PostgreSQL 13): one of the
     * XACT_* constants, or null when the target could not be asked. $xid is
     * what MigrationExecutor stored: the plain number of the transaction.
     */
    public function transactionStatus(Connection $connection, string $xid): ?string
    {
        if ($connection->driver !== DbDriver::Pgsql || preg_match('/^\d{1,20}$/', $xid) !== 1) {
            return null;
        }

        $status = $this->withControl($connection, function (DatabaseConnection $db) use ($xid): string {
            $version = (int) $db->scalar("SELECT current_setting('server_version_num')");

            $answer = $version >= self::PG_XACT_STATUS_MIN_VERSION
                ? $db->scalar('SELECT pg_xact_status(CAST(? AS xid8))', [$xid])
                : $db->scalar('SELECT txid_status(CAST(? AS bigint))', [$xid]);

            return in_array($answer, [self::XACT_COMMITTED, self::XACT_ABORTED, self::XACT_IN_PROGRESS], true) ? $answer : self::XACT_UNKNOWN;
        });

        return is_string($status) ? $status : null;
    }

    /**
     * Run $callback on a short-lived control connection with the main identity
     * and return its answer, or null when the target could not be reached or
     * the callback threw. Class and code only go to the log: the message can
     * quote host or user names.
     *
     * @template T
     *
     * @param  callable(DatabaseConnection): T  $callback
     * @return T|null
     */
    private function withControl(Connection $connection, callable $callback): mixed
    {
        $name = null;

        try {
            $name = $this->factory->configureControl($connection);

            return $callback(DB::connection($name));
        } catch (Throwable $e) {
            Log::warning('Could not ask the target about a migration session.', [
                'connection_id' => $connection->id,
                'exception' => $e::class,
                'code' => (string) ($e->getPrevious()?->getCode() ?? $e->getCode()),
            ]);

            return null;
        } finally {
            if ($name !== null) {
                DB::purge($name);
                config(["database.connections.{$name}" => null]);
            }
        }
    }

    /**
     * Send the signal over the control connection $name, in a process of its
     * own when that connection goes to a server.
     *
     * @param  array{connection_id: int, read_identity: bool}  $context  for the log of a process that failed
     *
     * @throws ProcessTimedOutException when the target did not answer in time
     */
    private function deliver(string $name, DbDriver $driver, int $pid, ?string $token, array $context): bool
    {
        $config = (array) config("database.connections.{$name}");

        if (! in_array($config['driver'] ?? null, self::SERVER_DRIVERS, true) || ! function_exists('proc_open')) {
            return self::signal(DB::connection($name), $driver, $pid, $token);
        }

        // Errors go to stderr, so that stdout holds the report alone.
        $process = new Process([php_binary(), '-d', 'display_errors=stderr', '-r', self::SIGNAL_SCRIPT, '--', base_path('vendor/autoload.php')]);
        $process->setInput(serialize(['config' => $config, 'driver' => $driver->value, 'pid' => $pid, 'token' => $token]));
        $process->setTimeout(self::SIGNAL_TIMEOUT_SECONDS);

        // Killed, and ProcessTimedOutException thrown, when it runs too long.
        $exitCode = $process->run();

        if ($exitCode !== self::SIGNAL_DELIVERED && $exitCode !== self::SIGNAL_REFUSED) {
            // The process writes the class and code of what went wrong, never a message.
            $report = json_decode($process->getOutput(), true);

            Log::warning('Could not signal the target session to stop a statement.', [
                ...$context,
                'exception' => $report['exception'] ?? null,
                'code' => $report['code'] ?? null,
                'exit_code' => $exitCode,
            ]);
        }

        return $exitCode === self::SIGNAL_DELIVERED;
    }

    /**
     * The body of the signalling process (deliver()). It runs without the
     * application: only the autoloader, the connection settings it is given and
     * signal(). Returns the exit code.
     */
    public static function runSignalProcess(string $task): int
    {
        try {
            // Its own deadline too, so it does not outlive a parent that was killed while it waited.
            if (function_exists('pcntl_alarm')) {
                pcntl_alarm(self::SIGNAL_TIMEOUT_SECONDS + 2);
            }

            ['config' => $config, 'driver' => $driver, 'pid' => $pid, 'token' => $token] = unserialize($task, ['allowed_classes' => false]);

            $factory = new ConnectionFactory(new Container);
            $db = $factory->make($config, 'queryproxy_signal');
            // What a connection of the application has too: a lost one is opened once more, and the error of that try
            // is the one reported, not "no reconnector".
            $db->setReconnector(fn (DatabaseConnection $lost) => $lost->setPdo($factory->make($config, 'queryproxy_signal')->getRawPdo()));

            return self::signal($db, DbDriver::from($driver), $pid, $token) ? self::SIGNAL_DELIVERED : self::SIGNAL_REFUSED;
        } catch (Throwable $e) {
            echo json_encode(['exception' => $e::class, 'code' => (string) ($e->getPrevious()?->getCode() ?? $e->getCode())]);

            return self::SIGNAL_FAILED;
        }
    }

    /** pdo_pgsql hands booleans back as bool; other paths as 't' / '1'. */
    private function isTrue(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    private static function signal(DatabaseConnection $db, DbDriver $driver, int $pid, ?string $token): bool
    {
        // $pid is an int, so interpolating it into the statements that cannot take a parameter is safe.
        switch ($driver) {
            case DbDriver::Pgsql:
                if ($token !== null && preg_match(self::COCKROACH_STAMP, $token, $session) === 1) {
                    return self::cancelCockroach($db, $session[1]);
                }

                // Another role's row shows no backend_start, so the stamp also
                // keeps the wrong identity from "succeeding" on a foreign session.
                return $token === null
                    ? (bool) $db->scalar('SELECT pg_cancel_backend(?)', [$pid])
                    : (bool) $db->scalar(
                        'SELECT pg_cancel_backend(pid) FROM pg_stat_activity WHERE pid = ? AND backend_start = CAST(? AS timestamptz)',
                        [$pid, $token],
                    );

            case DbDriver::Mysql:
            case DbDriver::Mariadb:
                return $db->unprepared('KILL QUERY '.$pid);

            case DbDriver::Sqlsrv:
                if ($token === null || preg_match(self::SQLSRV_STAMP, $token) !== 1) {
                    return false;
                }

                // CONVERT with style 121 reads the stamp the same way whatever
                // the login's language or DATEFORMAT is; a bare string literal
                // would be read as day-first (or fail) under, say, British.
                $match = "SELECT 1 FROM sys.dm_exec_sessions WHERE session_id = {$pid} AND login_time = CONVERT(datetime, '{$token}', 121)";

                // Check first so a session that is already gone (or not ours)
                // reports false; the batch re-checks, so the KILL itself only
                // ever runs against the stamped session.
                if (! $db->selectOne($match)) {
                    return false;
                }

                return $db->unprepared("IF EXISTS ({$match}) KILL {$pid}");

            default:
                return false;
        }
    }

    /**
     * CockroachDB: cancel the statements the session $sessionId is running.
     * The session is looked up first because CANCEL QUERIES reports success
     * whether it found a statement or not; a session that is gone (or one this
     * login may not see) answers false, like pg_cancel_backend does for a
     * process it cannot signal. $sessionId was matched against 32 hex digits
     * by the caller and is bound anyway.
     *
     * "true" means the CANCEL was issued for a session that exists, not that a
     * statement stopped. While a read runs inside a server-side cursor,
     * CockroachDB ignores it until the cursor's query has been evaluated, so
     * the statement runs on until the statement timeout cuts it (writes are
     * interrupted at once). docs/compatibility.md, "Stopping a read".
     */
    private static function cancelCockroach(DatabaseConnection $db, string $sessionId): bool
    {
        if ((int) $db->scalar('SELECT count(*) FROM [SHOW CLUSTER SESSIONS] WHERE session_id = ?', [$sessionId]) < 1) {
            return false;
        }

        $db->statement('CANCEL QUERIES SELECT query_id FROM [SHOW CLUSTER STATEMENTS] WHERE session_id = ?', [$sessionId]);

        return true;
    }
}
