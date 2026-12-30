<?php

namespace App\Services\Execution;

use App\Enums\DbDriver;
use App\Support\ExecutionTimeout;
use Illuminate\Database\Connection as DatabaseConnection;
use PDO;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Database-side session hardening for a query run against a target database.
 *
 * Two jobs, both done by the database itself so they hold even when the
 * application-side guard misses something:
 *
 *  - Read-only: a read request runs inside a READ ONLY transaction
 *    (pgsql, mysql, mariadb) or a `query_only` session (sqlite). SQL Server
 *    has no engine-level read-only mode (`ApplicationIntent=ReadOnly` only
 *    routes to a replica and protects nothing), so there the protection is
 *    the connection's separate read user.
 *  - Timeouts: statement and lock timeouts are derived from
 *    QUERYPROXY_EXECUTION_TIMEOUT and QUERYPROXY_LOCK_TIMEOUT, so the
 *    database stops a runaway statement before the queue job is killed.
 *
 * The READ ONLY transaction is always opened through Laravel's
 * beginTransaction(): a connection inside a transaction is never silently
 * re-established and re-run (a fresh session would be writable).
 *
 * CockroachDB (reached through the pgsql driver) commits the open transaction
 * before a DDL statement (autocommit_before_ddl), exactly like MySQL's
 * implicit commit, so there the read-only setting is also made session-wide
 * (default_transaction_read_only). YugabyteDB behaves like PostgreSQL here.
 */
class TargetSession
{
    /** @var WeakMap<PDO, true>|null connections currently switched to unbuffered fetch */
    private ?WeakMap $unbuffered = null;

    /** Seconds the database stops before the job's own execution timeout. */
    public const STATEMENT_TIMEOUT_MARGIN = 5;

    /** PDO_SQLSRV's query timeout attribute (PDO::SQLSRV_ATTR_QUERY_TIMEOUT). */
    private const SQLSRV_ATTR_QUERY_TIMEOUT = 1001;

    /** PDO MySQL's buffered-query attribute (Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, formerly PDO::MYSQL_ATTR_USE_BUFFERED_QUERY). */
    private const MYSQL_ATTR_USE_BUFFERED_QUERY = 1000;

    private const LIMIT_ATTEMPTS = 3;

    /** Error text fragments (lower case) that mean "write attempted in a read-only session". */
    private const READ_ONLY_VIOLATIONS = [
        'sqlstate[25006]',
        'read-only transaction',
        'read only transaction',
        'read-only option',
        'readonly database',
        'read-only database',
    ];

    public function executionTimeoutSeconds(): int
    {
        return ExecutionTimeout::resolve((string) config('queryproxy.execution_timeout'));
    }

    /** Database-side statement timeout: the execution timeout minus a margin. */
    public function statementTimeoutSeconds(): int
    {
        return max(1, $this->executionTimeoutSeconds() - self::STATEMENT_TIMEOUT_MARGIN);
    }

    public function lockTimeoutSeconds(): int
    {
        return ExecutionTimeout::resolveLock((string) config('queryproxy.lock_timeout'));
    }

    /**
     * PDO options to merge into the target connection's config.
     *
     * @return array<int, int>
     */
    public function pdoOptions(DbDriver $driver): array
    {
        return match ($driver) {
            // sqlsrv has no statement_timeout setting; the driver enforces it.
            DbDriver::Sqlsrv => [self::sqlsrvQueryTimeoutAttribute() => $this->statementTimeoutSeconds()],
            // For sqlite PDO::ATTR_TIMEOUT is the busy timeout (lock wait).
            DbDriver::Sqlite => [PDO::ATTR_TIMEOUT => $this->lockTimeoutSeconds()],
            default => [],
        };
    }

    /**
     * Statements that set the session's statement / lock timeouts.
     *
     * With $transactional the pgsql settings are SET LOCAL (scoped to the
     * open transaction, gone at commit). Outside a transaction SET LOCAL does
     * nothing, so a lone pgsql statement gets a session-level SET instead;
     * it cannot be wrapped in a transaction because VACUUM and
     * CREATE INDEX CONCURRENTLY refuse to run inside one. The connection is
     * per request and purged afterwards. Behind a transaction-pooling proxy
     * (pgbouncer) a session-level SET may not stay on the same backend.
     *
     * $statementSeconds replaces the derived statement timeout for a session
     * that must stay much shorter than a query run, such as the schema read.
     *
     * @return list<string>
     */
    public function limitStatements(DbDriver $driver, bool $transactional, ?int $statementSeconds = null): array
    {
        // An idle transaction may outlive a normal run's statements up to the
        // execution timeout, but never a session with its own short limit.
        $idleMs = ($statementSeconds !== null ? max(1, $statementSeconds) : $this->executionTimeoutSeconds()) * 1000;
        $statementSeconds = $statementSeconds !== null ? max(1, $statementSeconds) : $this->statementTimeoutSeconds();
        $statementMs = $statementSeconds * 1000;
        $lockMs = $this->lockTimeoutSeconds() * 1000;
        $lockSeconds = $this->lockTimeoutSeconds();

        return match ($driver) {
            DbDriver::Pgsql => $transactional
                ? [
                    "SET LOCAL statement_timeout = {$statementMs}",
                    "SET LOCAL lock_timeout = {$lockMs}",
                    "SET LOCAL idle_in_transaction_session_timeout = {$idleMs}",
                ]
                : [
                    "SET statement_timeout = {$statementMs}",
                    "SET lock_timeout = {$lockMs}",
                ],
            // MAX_EXECUTION_TIME is in milliseconds and applies to SELECT only.
            DbDriver::Mysql => [
                "SET SESSION MAX_EXECUTION_TIME = {$statementMs}",
                "SET SESSION innodb_lock_wait_timeout = {$lockSeconds}",
            ],
            // max_statement_time is in seconds and applies to every statement.
            DbDriver::Mariadb => [
                "SET SESSION max_statement_time = {$statementSeconds}",
                "SET SESSION innodb_lock_wait_timeout = {$lockSeconds}",
            ],
            DbDriver::Sqlsrv => ["SET LOCK_TIMEOUT {$lockMs}"],
            DbDriver::Sqlite => [],
        };
    }

    /**
     * Set the limits of a write run: those of limitStatements() and, on MySQL
     * and MariaDB, the metadata lock timeout. A DDL statement on a table that
     * another session is using waits for a metadata lock, which
     * innodb_lock_wait_timeout (row locks) does not cover, and the server
     * default of lock_wait_timeout is a day (MariaDB) or a year (MySQL). A
     * read does not come through here, see beginReadOnly().
     */
    public function applyLimits(DatabaseConnection $db, DbDriver $driver, bool $transactional): void
    {
        $statements = $this->limitStatements($driver, $transactional);

        if (in_array($driver, [DbDriver::Mysql, DbDriver::Mariadb], true)) {
            $statements[] = "SET SESSION lock_wait_timeout = {$this->lockTimeoutSeconds()}";
        }

        $this->sendLimitStatements($db, $statements);
    }

    /** @param  list<string>  $statements */
    private function sendLimitStatements(DatabaseConnection $db, array $statements): void
    {
        // Outside a transaction Laravel re-runs only the statement that hit a
        // lost connection, on the new session; the ones before it stay on the
        // old one. Whenever the PDO changed while the limits were being set,
        // set all of them again so they end up on the session that is used.
        for ($attempt = 0; $attempt < self::LIMIT_ATTEMPTS && $statements !== []; $attempt++) {
            $pdo = $db->getPdo();

            foreach ($statements as $statement) {
                $db->unprepared($statement);
            }

            if ($db->getPdo() === $pdo) {
                return;
            }
        }

        if ($statements !== []) {
            throw new RuntimeException('The database connection kept dropping while the session timeouts were being set.');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Migration sessions (ADR-031)
    |--------------------------------------------------------------------------
    | A migration runs on a session of its own with its own limits. These are
    | new methods on purpose: the limits of a query run above are unchanged.
    */

    /** The PostgreSQL idle-in-transaction limit of a migration session, in seconds. */
    public const MIGRATION_IDLE_TRANSACTION_SECONDS = 60;

    /** How often PostgreSQL 14+ checks that the client of a long statement is still there, in milliseconds. */
    private const CLIENT_CONNECTION_CHECK_MS = 10_000;

    /** First PostgreSQL version (server_version_num) that has client_connection_check_interval. */
    private const CLIENT_CONNECTION_CHECK_MIN_VERSION = 140000;

    /** How long a migration statement waits for a table or metadata lock, in seconds. */
    public function migrationLockTimeoutSeconds(): int
    {
        return max(1, (int) config('queryproxy.migrations.lock_timeout', ExecutionTimeout::LOCK_DEFAULT));
    }

    /**
     * Statements that set the limits of a migration session.
     *
     * The statement timeout sits just under the migration's own timeout, so the
     * database stops a runaway statement before the job is killed (pgsql and
     * MariaDB; MySQL has no server-side limit for DDL or DML, the job timeout is
     * its only bound). The lock timeouts are the real production protection: a
     * waiting ALTER queues every later reader behind it. On MySQL and MariaDB
     * that is lock_wait_timeout (metadata locks), which innodb_lock_wait_timeout
     * (row locks) does not cover.
     *
     * With $transactional the pgsql settings are SET LOCAL, so they must be sent
     * after BEGIN; otherwise they are session-level (a statement that cannot run
     * in a transaction block, such as CREATE INDEX CONCURRENTLY). A migration may
     * change them itself afterwards; that is allowed (ADR-031).
     *
     * @return list<string>
     */
    public function migrationLimitStatements(DbDriver $driver, bool $transactional, int $timeoutSeconds): array
    {
        $statementSeconds = max(1, $timeoutSeconds - self::STATEMENT_TIMEOUT_MARGIN);
        $statementMs = $statementSeconds * 1000;
        $lockSeconds = $this->migrationLockTimeoutSeconds();
        $lockMs = $lockSeconds * 1000;
        $idleMs = self::MIGRATION_IDLE_TRANSACTION_SECONDS * 1000;

        return match ($driver) {
            DbDriver::Pgsql => $transactional
                ? [
                    "SET LOCAL statement_timeout = {$statementMs}",
                    "SET LOCAL lock_timeout = {$lockMs}",
                    "SET LOCAL idle_in_transaction_session_timeout = {$idleMs}",
                ]
                : [
                    "SET statement_timeout = {$statementMs}",
                    "SET lock_timeout = {$lockMs}",
                ],
            DbDriver::Mysql => [
                "SET SESSION lock_wait_timeout = {$lockSeconds}",
                "SET SESSION innodb_lock_wait_timeout = {$lockSeconds}",
            ],
            DbDriver::Mariadb => [
                "SET SESSION max_statement_time = {$statementSeconds}",
                "SET SESSION lock_wait_timeout = {$lockSeconds}",
                "SET SESSION innodb_lock_wait_timeout = {$lockSeconds}",
            ],
            default => [],
        };
    }

    /**
     * Send the migration limits. The caller has already forbidden reconnecting,
     * so a dropped connection surfaces as an error instead of the limits being
     * set again on a new session.
     */
    public function applyMigrationLimits(DatabaseConnection $db, DbDriver $driver, bool $transactional, int $timeoutSeconds): void
    {
        foreach ($this->migrationLimitStatements($driver, $transactional, $timeoutSeconds) as $statement) {
            $db->unprepared($statement);
        }
    }

    /**
     * PostgreSQL 14+: let the server notice that the client of a long statement
     * is gone and stop the statement (and its transaction) within seconds,
     * instead of running it to the end for nobody. Session-level and sent before
     * BEGIN: on an older server, or where the setting is locked (managed
     * services), the failed SET would abort the transaction. Returns whether the
     * setting is in place; false is not an error, the reaper cleans up instead.
     */
    public function enableClientConnectionCheck(DatabaseConnection $db, int $serverVersionNum): bool
    {
        if ($serverVersionNum < self::CLIENT_CONNECTION_CHECK_MIN_VERSION) {
            return false;
        }

        try {
            $db->unprepared('SET client_connection_check_interval = '.self::CLIENT_CONNECTION_CHECK_MS);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Refuse to migrate on a MySQL / MariaDB session that cannot be vouched for:
     * a sql_mode that changes how quotes and backslashes are read (the guard read
     * the script with the default mode, ADR-012), or a default database that is
     * the server's own `mysql` schema (a bare table name would resolve in it).
     * Other drivers have neither and pass.
     *
     * @throws RuntimeException
     */
    public function assertMigrationSessionSafe(DatabaseConnection $db, DbDriver $driver): void
    {
        if (! in_array($driver, [DbDriver::Mysql, DbDriver::Mariadb], true)) {
            return;
        }

        $flags = array_map(
            fn (string $flag) => strtoupper(trim($flag)),
            explode(',', (string) $db->scalar('SELECT @@SESSION.sql_mode')),
        );
        $found = array_values(array_intersect(['NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES'], $flags));

        if ($found !== []) {
            throw new RuntimeException(sprintf(
                'Refusing to migrate: the %s session sql_mode includes %s, which changes how quotes and backslashes are read, '.
                'so QueryProxy cannot vouch that the SQL it checked is the SQL the server would run. '.
                'Find what sets it on the session, remove it, and retry.',
                $driver->label(),
                implode(' and ', $found),
            ));
        }

        $database = $db->scalar('SELECT DATABASE()');

        if (is_string($database) && strtolower($database) === 'mysql') {
            throw new RuntimeException(sprintf(
                'Refusing to migrate: the default database of the %s connection is the server\'s system schema, '.
                'so a table name without a schema would resolve inside it. '.
                'Change the connection\'s default database to the application database and retry.',
                $driver->label(),
            ));
        }
    }

    /**
     * Put the session into read-only mode and, where the engine has one, open
     * the READ ONLY transaction the read runs in. Pair with endReadOnly().
     *
     * $statementSeconds overrides the statement timeout for this session only
     * (the schema read uses its own, shorter one).
     */
    public function beginReadOnly(DatabaseConnection $db, DbDriver $driver, ?int $statementSeconds = null): void
    {
        switch ($driver) {
            case DbDriver::Pgsql:
                // Before the transaction opens: the session-wide setting has to
                // be there when a DDL statement commits the transaction away.
                // If beginTransaction() had to reconnect, the new session never
                // saw it: fail closed, as on MySQL below.
                $cockroach = $this->isCockroach($db);
                $pdo = $db->getPdo();

                if ($cockroach) {
                    $db->unprepared('SET default_transaction_read_only = on');
                }

                $db->beginTransaction();

                if ($cockroach && $db->getPdo() !== $pdo) {
                    $db->rollBack();

                    throw new RuntimeException('The database connection was re-established while opening the read-only transaction; refusing to run the read on a writable session.');
                }

                $db->unprepared('SET TRANSACTION READ ONLY');
                $this->sendLimitStatements($db, $this->limitStatements($driver, true, $statementSeconds));

                break;

            case DbDriver::Mysql:
            case DbDriver::Mariadb:
                $this->sendLimitStatements($db, $this->limitStatements($driver, false, $statementSeconds));

                // Session-wide, not "SET TRANSACTION READ ONLY": that form
                // covers only the next transaction, and MySQL ends the open
                // one with an implicit commit before DDL, TRUNCATE, GRANT and
                // the like. The statement would then run in autocommit mode
                // on a writable session. The session value also holds for
                // every transaction after such a commit. If beginTransaction()
                // had to reconnect, the new session never saw it: fail closed.
                $pdo = $db->getPdo();
                $db->unprepared('SET SESSION TRANSACTION READ ONLY');
                $db->beginTransaction();

                if ($db->getPdo() !== $pdo) {
                    $db->rollBack();

                    throw new RuntimeException('The database connection was re-established while opening the read-only transaction; refusing to run the read on a writable session.');
                }

                // Rows are streamed from the server, never copied into PHP
                // memory first. Done only now, inside the transaction, so the
                // statements above (and any reconnect) ran buffered.
                $this->disableBufferedFetch($db);

                break;

            case DbDriver::Sqlite:
                $this->sendLimitStatements($db, $this->limitStatements($driver, false, $statementSeconds));
                $db->unprepared('PRAGMA query_only = ON');

                break;

            case DbDriver::Sqlsrv:
                // No engine-level read-only mode; the read user is the protection.
                $this->sendLimitStatements($db, $this->limitStatements($driver, false, $statementSeconds));

                // The query timeout is a driver attribute fixed when the
                // connection opened, so a shorter one is set on the open PDO.
                if ($statementSeconds !== null) {
                    $db->getPdo()->setAttribute(self::sqlsrvQueryTimeoutAttribute(), max(1, $statementSeconds));
                }

                break;
        }
    }

    /**
     * Whether the server behind a pgsql connection is CockroachDB, asked of
     * the server itself with version() (one round trip per read request, the
     * same test BackendCanceller applies). The server_version the driver
     * reports is deliberately not used as a shortcut: if its format ever
     * changed, or a proxy rewrote it, CockroachDB would go unrecognised and
     * the read-only guarantee would be dropped without notice.
     */
    private function isCockroach(DatabaseConnection $db): bool
    {
        if ($db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            return false;
        }

        return str_starts_with((string) $db->scalar('SELECT version()'), 'CockroachDB');
    }

    public function endReadOnly(DatabaseConnection $db, bool $commit): void
    {
        $this->restoreBufferedFetch($db);

        if ($db->transactionLevel() < 1) {
            return;
        }

        // Laravel still counts the transaction, but the server may have closed
        // it already (MySQL commits implicitly before DDL and similar). What
        // ran after that point ran outside the READ ONLY transaction: say so
        // instead of letting commit() fail with a bare "no active transaction".
        // A rollback is cleanup after an error that is already being
        // reported, so it only resets Laravel's counter and never throws.
        if (! $db->getPdo()->inTransaction()) {
            try {
                // The server has nothing left to roll back.
                $db->rollBack();
            } catch (Throwable) {
            }

            if ($commit) {
                throw new RuntimeException('The transaction this read ran in was ended by the statement itself (implicit commit); the statement ran outside it, so the read is refused.');
            }

            return;
        }

        if ($commit) {
            $db->commit();

            return;
        }

        try {
            $db->rollBack();
        } catch (Throwable) {
            // The original error is what matters; a dead connection rolls back on its own.
        }
    }

    /**
     * Whether $error (or anything it wraps) is the database refusing a write
     * inside a read-only session.
     */
    public static function isReadOnlyViolation(Throwable $error): bool
    {
        for ($current = $error; $current !== null; $current = $current->getPrevious()) {
            $message = strtolower($current->getMessage());

            foreach (self::READ_ONLY_VIOLATIONS as $needle) {
                if (str_contains($message, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Stop PDO MySQL from buffering whole result sets client-side.
     *
     * An unbuffered connection cannot run another statement until the open
     * result is consumed or freed, so the caller must release the result
     * before endReadOnly() and must not query the same connection meanwhile.
     * Fails closed: if the attribute cannot be set, the read does not run,
     * because it could silently pull a huge result into memory.
     */
    private function disableBufferedFetch(DatabaseConnection $db): void
    {
        $pdo = $db->getPdo();

        if (! $pdo->setAttribute(self::mysqlBufferedQueryAttribute(), false)) {
            throw new RuntimeException('Could not switch the database connection to unbuffered fetch; refusing to run the read.');
        }

        $this->unbuffered ??= new WeakMap;
        $this->unbuffered[$pdo] = true;
    }

    /** Back to buffered mode, so the COMMIT and anything after it run normally. */
    private function restoreBufferedFetch(DatabaseConnection $db): void
    {
        $pdo = $db->getRawPdo();

        if (! $pdo instanceof PDO || ! isset($this->unbuffered[$pdo])) {
            return;
        }

        unset($this->unbuffered[$pdo]);

        try {
            $pdo->setAttribute(self::mysqlBufferedQueryAttribute(), true);
        } catch (Throwable) {
            // A dead connection is discarded by the caller anyway.
        }
    }

    private static function mysqlBufferedQueryAttribute(): int
    {
        return defined('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')
            ? (int) constant('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')
            : self::MYSQL_ATTR_USE_BUFFERED_QUERY;
    }

    private static function sqlsrvQueryTimeoutAttribute(): int
    {
        return defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')
            ? (int) constant('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')
            : self::SQLSRV_ATTR_QUERY_TIMEOUT;
    }
}
