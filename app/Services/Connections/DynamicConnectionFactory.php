<?php

namespace App\Services\Connections;

use App\Enums\DbDriver;
use App\Models\Connection;
use App\Services\Execution\TargetSession;
use App\Services\Secrets\SecretReference;
use App\Services\Secrets\SecretResolutionException;
use App\Services\Secrets\SecretResolver;
use Closure;
use Illuminate\Database\Connection as DatabaseConnection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

class DynamicConnectionFactory
{
    /** Seconds a control connection may take to connect. */
    private const CONTROL_CONNECT_TIMEOUT = 5;

    public function __construct(
        private TargetSession $session,
        private TlsPemStore $pemStore = new TlsPemStore,
        private ?SecretResolver $secrets = null,
    ) {}

    /**
     * Register a runtime Laravel database connection for the given target
     * and return its connection name. Always purge() after use.
     */
    public function configure(Connection $connection): string
    {
        $this->assertAllowedTarget($connection);

        $name = $this->connectionName($connection);

        $this->register($connection, $name);

        return $name;
    }

    /**
     * Register a second runtime connection that logs in with the connection's
     * read-only identity (read_username / read_password) and return its name.
     * Only call this when $connection->hasReadCredentials(). purge() removes
     * it together with the main connection.
     */
    public function configureRead(Connection $connection): string
    {
        $this->assertAllowedTarget($connection);

        $name = $this->readConnectionName($connection);

        $this->register($connection, $name, readIdentity: true);

        return $name;
    }

    /**
     * Register a separate, short-lived runtime connection used only to signal
     * another session on the same target (stopping a running statement), and
     * return its name. It never shares the session of the run it controls.
     * Logs in as the read-only identity when $readIdentity is set. purge()
     * removes it together with the other runtime connections.
     */
    public function configureControl(Connection $connection, bool $readIdentity = false): string
    {
        $this->assertAllowedTarget($connection);

        $name = $this->controlConnectionName($connection, $readIdentity);

        $config = $this->configFor($connection, $readIdentity);

        // Bounded connect time: a stop must not hang on an unreachable host.
        if (in_array($connection->driver, [DbDriver::Pgsql, DbDriver::Mysql, DbDriver::Mariadb], true)) {
            $config['options'] = ($config['options'] ?? []) + [PDO::ATTR_TIMEOUT => self::CONTROL_CONNECT_TIMEOUT];
        }

        if ($connection->driver === DbDriver::Sqlsrv) {
            $config['login_timeout'] = self::CONTROL_CONNECT_TIMEOUT;
        }

        config(["database.connections.{$name}" => $config]);

        return $name;
    }

    /**
     * Register a connection that user SQL runs on. Every session a pgsql one
     * opens must read plain strings the way the SQL guard does: a backslash in
     * a '...' string is a plain character. With standard_conforming_strings off
     * the server reads it as an escape and would run another statement than the
     * one that was checked, so the session is checked before it is handed out.
     */
    private function register(Connection $connection, string $name, bool $readIdentity = false): void
    {
        $config = $this->configFor($connection, $readIdentity);
        config(["database.connections.{$name}" => $config]);

        if ($connection->driver !== DbDriver::Pgsql) {
            return;
        }

        // Creates the connection object only, nothing is sent until it is used.
        $db = DB::connection($name);
        $this->checkOnOpen($db, $config, $name);

        // A reconnect gives the object a new, unchecked way to open.
        $db->setReconnector(function (DatabaseConnection $db) use ($config, $name): void {
            DB::reconnect($db->getNameWithReadWriteType());
            $this->checkOnOpen($db, $config, $name);
        });
    }

    /** @return array<string, string> */
    protected function pgsqlStartupSettings(): array
    {
        return ['standard_conforming_strings' => 'on'];
    }

    /**
     * Wrap the step that opens the connection's PDO, so that the session is
     * checked before the caller gets it. A session that fails is not kept: the
     * next use opens and checks another.
     *
     * @param  array<string, mixed>  $config
     */
    private function checkOnOpen(DatabaseConnection $db, array $config, string $name): void
    {
        $asConfigured = $db->getRawPdo();

        // Already open (checked then), or a driver-level extension's own PDO.
        if (! $asConfigured instanceof Closure) {
            return;
        }

        // The same connection settings, TLS included, plus the start-up ones.
        $askingForOn = app('db.factory')
            ->make($config + ['server_options' => $this->pgsqlStartupSettings()], $name)
            ->getRawPdo();

        $db->setPdo(fn (): PDO => $this->openPgsqlSession($asConfigured, $askingForOn));
    }

    /**
     * The first login is the configured one, with nothing added: a target
     * whose setting is on sees no difference, whatever stands in front of it,
     * and a failed login is reported as it is and not tried again. Only a
     * session that comes up with the setting off is replaced by a second login
     * that asks for on at start-up. That is a start-up parameter and not a SET,
     * because RESET ALL and DISCARD ALL give a session back its start-up
     * values.
     *
     * @param  Closure(): PDO  $asConfigured
     * @param  Closure(): PDO  $askingForOn
     *
     * @throws RuntimeException when no session with the setting on can be had
     */
    private function openPgsqlSession(Closure $asConfigured, Closure $askingForOn): PDO
    {
        $pdo = $asConfigured();

        if ($this->readsStandardStrings($pdo)) {
            return $pdo;
        }

        // Closed before the second login: the role may be limited to one connection.
        unset($pdo);

        $refusal = 'Refusing to run: standard_conforming_strings is off on this PostgreSQL session and QueryProxy could not set it on, '.
            'so it cannot vouch that the SQL it checked is the SQL the server would run. '.
            'QueryProxy asks for it with a start-up parameter; a connection pooler in front of the server may drop or refuse that. '.
            'Set standard_conforming_strings = on for the server, the database or the role, or connect without the pooler.';

        try {
            $pdo = $askingForOn();
        } catch (PDOException $e) {
            throw new RuntimeException($refusal.' The login that asked for it failed: '.$e->getMessage(), previous: $e);
        }

        if (! $this->readsStandardStrings($pdo)) {
            throw new RuntimeException($refusal);
        }

        return $pdo;
    }

    /**
     * Whether the session reads the setting as on, and would again after
     * RESET ALL: a pooler may have applied it with a SET that a reset undoes.
     * RESET is how to ask that on every PostgreSQL-compatible server. SHOW is a
     * command of its own, nothing on the target can answer for it.
     */
    private function readsStandardStrings(PDO $pdo): bool
    {
        $pdo->exec('RESET standard_conforming_strings');

        // Emulated: nothing is prepared on the server, which a transaction pooler could not keep track of.
        $show = $pdo->prepare('SHOW standard_conforming_strings', [PDO::ATTR_EMULATE_PREPARES => true]);
        $show->execute();

        return $show->fetchColumn() === 'on';
    }

    /**
     * Guard against connections that target QueryProxy itself: the app's own
     * SQLite file (or any file under the application directory) and the app's
     * own database server would expose stored credentials, password hashes
     * and sessions to the query flow. Operators can extend the blocklist via
     * QUERYPROXY_CONNECTION_HOST_DENYLIST.
     *
     * @return list<string>
     */
    public function targetViolations(Connection $connection): array
    {
        $violations = [];

        if ($connection->driver === DbDriver::Sqlite) {
            $canonical = $this->canonicalPath((string) $connection->database);

            if ($canonical === null) {
                $violations[] = 'SQLite database path could not be resolved (the directory must exist).';

                return $violations;
            }

            $appRoot = realpath(base_path()) ?: base_path();

            if (str_starts_with($canonical, rtrim($appRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
                $violations[] = 'SQLite connections may not target files inside the QueryProxy application directory.';
            }

            $allowedDir = config('queryproxy.sqlite_allowed_dir');

            if (is_string($allowedDir) && $allowedDir !== '') {
                $allowedRoot = realpath($allowedDir) ?: $allowedDir;

                if (! str_starts_with($canonical, rtrim($allowedRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
                    $violations[] = 'SQLite connections must live inside the configured QUERYPROXY_SQLITE_ALLOWED_DIR.';
                }
            }

            return $violations;
        }

        $host = strtolower((string) $connection->host);

        foreach ((array) config('queryproxy.connection_host_denylist', []) as $denied) {
            if ($host === strtolower(trim((string) $denied))) {
                $violations[] = "Connections to host \"{$connection->host}\" are blocked on this instance.";
            }
        }

        if ($this->targetsOwnDatabase($connection)) {
            $violations[] = "Connections may not target QueryProxy's own application database.";
        }

        return $violations;
    }

    private function assertAllowedTarget(Connection $connection): void
    {
        $violations = $this->targetViolations($connection);

        if ($violations !== []) {
            throw new InvalidArgumentException($violations[0]);
        }
    }

    private function targetsOwnDatabase(Connection $connection): bool
    {
        $own = (array) config('database.connections.'.config('database.default'), []);

        if (($own['driver'] ?? null) !== $connection->driver->value) {
            return false;
        }

        $loopback = ['localhost', '127.0.0.1', '::1'];
        $ownHost = strtolower((string) ($own['host'] ?? ''));
        $host = strtolower((string) $connection->host);
        $sameHost = $ownHost === $host
            || (in_array($ownHost, $loopback, true) && in_array($host, $loopback, true));

        $ownPort = (int) ($own['port'] ?? $connection->driver->defaultPort());
        $port = (int) ($connection->port ?: $connection->driver->defaultPort());

        return $sameHost
            && $ownPort === $port
            && strcasecmp((string) ($own['database'] ?? ''), (string) $connection->database) === 0;
    }

    private function canonicalPath(string $path): ?string
    {
        $resolved = realpath($path);

        if ($resolved !== false) {
            return $resolved;
        }

        $dir = realpath(dirname($path));

        return $dir === false ? null : $dir.DIRECTORY_SEPARATOR.basename($path);
    }

    /** Strip connection identifiers / credentials out of a driver error message. */
    public function redactError(?string $message, Connection $connection): ?string
    {
        if ($message === null) {
            return null;
        }

        $secrets = array_values(array_filter([
            $connection->password,
            $connection->username,
            $connection->read_password,
            $connection->read_username,
            // Values resolved from an external secret store (ADR-028), if still cached.
            $this->secrets()->peek($connection->password),
            $this->secrets()->peek($connection->read_password),
            $connection->host,
            $connection->database,
        ], fn ($value) => is_string($value) && $value !== ''));

        // strtr takes the longest value first at each place and does not read its own replacements again. One
        // value after another would leave part of a host that holds the user name or the password. The mark
        // stands for itself, so that a second pass does not find a value inside it.
        return $secrets === [] ? $message : strtr($message, array_fill_keys($secrets, '[redacted]') + ['[redacted]' => '[redacted]']);
    }

    public function purge(Connection $connection): void
    {
        $names = [
            $this->connectionName($connection),
            $this->readConnectionName($connection),
            $this->controlConnectionName($connection, false),
            $this->controlConnectionName($connection, true),
        ];

        foreach ($names as $name) {
            DB::purge($name);
            config(["database.connections.{$name}" => null]);
        }
    }

    /**
     * Try to connect and run a trivial probe query. `tls` reports the
     * configured TLS state and, where the server lets the login see it,
     * whether the live session is actually encrypted.
     *
     * @return array{ok: bool, latency_ms: float|null, error: string|null, tls: array{state: string, mode: string|null, encrypted: bool|null}}
     */
    public function test(Connection $connection): array
    {
        $readProbe = false;
        $tls = ['state' => $connection->tlsState(), 'mode' => $connection->tlsMode(), 'encrypted' => null];

        try {
            $name = $this->configure($connection);

            $start = hrtime(true);
            DB::connection($name)->select($this->probeQuery($connection->driver));
            $latency = (hrtime(true) - $start) / 1_000_000;

            $tls['encrypted'] = $this->sessionIsEncrypted($name, $connection->driver);

            if ($connection->hasReadCredentials() && $connection->driver !== DbDriver::Sqlite) {
                $readProbe = true;
                DB::connection($this->configureRead($connection))->select($this->probeQuery($connection->driver));
            }

            return ['ok' => true, 'latency_ms' => round($latency, 1), 'error' => null, 'tls' => $tls];
        } catch (Throwable $e) {
            $error = $this->redactError($e->getMessage(), $connection);

            return [
                'ok' => false,
                'latency_ms' => null,
                'error' => $readProbe ? 'Read credentials: '.$error : $error,
                'tls' => $tls,
            ];
        } finally {
            $this->purge($connection);
        }
    }

    /**
     * Ask the server whether the current session is encrypted. Returns null
     * when the driver has no such view or the login may not read it.
     */
    private function sessionIsEncrypted(string $name, DbDriver $driver): ?bool
    {
        try {
            $connection = DB::connection($name);

            return match ($driver) {
                DbDriver::Pgsql => $this->truthy($connection->selectOne('select ssl from pg_stat_ssl where pid = pg_backend_pid()')?->ssl ?? null),
                DbDriver::Mysql, DbDriver::Mariadb => ($cipher = $connection->selectOne("show session status like 'Ssl_cipher'")) === null
                    ? null
                    : trim((string) (((array) $cipher)['Value'] ?? '')) !== '',
                DbDriver::Sqlsrv => $this->truthy($connection->selectOne('select encrypt_option from sys.dm_exec_connections where session_id = @@spid')?->encrypt_option ?? null),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }

    private function truthy(mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }

        return in_array(strtolower((string) $value), ['1', 't', 'true', 'yes', 'on'], true);
    }

    public function connectionName(Connection $connection): string
    {
        return 'queryproxy_target_'.$connection->id;
    }

    public function readConnectionName(Connection $connection): string
    {
        return $this->connectionName($connection).'_read';
    }

    public function controlConnectionName(Connection $connection, bool $readIdentity = false): string
    {
        return ($readIdentity ? $this->readConnectionName($connection) : $this->connectionName($connection)).'_control';
    }

    /**
     * @param  bool  $readIdentity  log in as read_username / read_password instead of the main identity
     * @return array<string, mixed>
     */
    public function configFor(Connection $connection, bool $readIdentity = false): array
    {
        $driver = $connection->driver;
        $options = $this->session->pdoOptions($driver);

        if ($driver === DbDriver::Sqlite) {
            return [
                'driver' => 'sqlite',
                'database' => $connection->database,
                'prefix' => '',
                'foreign_key_constraints' => true,
                'options' => $options,
            ];
        }

        $config = [
            'driver' => $driver->value,
            'host' => $connection->host,
            'port' => (int) ($connection->port ?: $driver->defaultPort()),
            'database' => $connection->database,
            'username' => $readIdentity ? $connection->read_username : $connection->username,
            'password' => $this->password($connection, $readIdentity),
            'prefix' => '',
        ];

        if ($options !== []) {
            $config['options'] = $options;
        }

        return match ($driver) {
            DbDriver::Mysql, DbDriver::Mariadb => $this->withMysqlTls($config + [
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'strict' => true,
            ], $connection),
            DbDriver::Pgsql => $this->withPgsqlTls($config + [
                'charset' => 'utf8',
                'search_path' => 'public',
            ], $connection),
            DbDriver::Sqlsrv => $this->withSqlsrvTls($config + [
                'charset' => 'utf8',
            ], $connection),
            default => $config,
        };
    }

    /**
     * The password the driver logs in with. A stored external secret reference
     * (ADR-028) is resolved here, right before the credentials go to the
     * driver, so the value exists only in this runtime config and in the
     * resolver's process-memory cache.
     *
     * @throws SecretResolutionException fail-closed; its message is generic and safe to show
     */
    private function password(Connection $connection, bool $readIdentity): string
    {
        $stored = $readIdentity ? $connection->read_password : $connection->password;

        if ($stored === null || $stored === '') {
            return '';
        }

        if (! SecretReference::looksLikeReference($stored)) {
            return $stored;
        }

        return $this->secrets()->resolve($stored, $connection, $readIdentity ? 'read_password' : 'password');
    }

    private function secrets(): SecretResolver
    {
        return $this->secrets ??= app(SecretResolver::class);
    }

    /**
     * PostgreSQL: sslmode is always explicit; libpq enforces `require` and up
     * (no plaintext fallback). PEM files are passed by path.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function withPgsqlTls(array $config, Connection $connection): array
    {
        $config['sslmode'] = $connection->tlsMode();

        $paths = $this->pemStore->sync($connection);

        foreach (['ca' => 'sslrootcert', 'cert' => 'sslcert', 'key' => 'sslkey'] as $kind => $key) {
            if (isset($paths[$kind])) {
                $config[$key] = $paths[$kind];
            }
        }

        return $config;
    }

    /**
     * MySQL/MariaDB (pdo_mysql / mysqlnd). Setting only VERIFY_SERVER_CERT does
     * NOT switch TLS on: mysqlnd then logs in over plaintext. TLS is requested
     * by any of CA / cert / key / cipher, and when the server offers no TLS
     * mysqlnd aborts before sending credentials. So a trigger option is always
     * present when TLS is required, and verification is always explicit.
     * With no mode set (existing connections) nothing is added: driver default.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function withMysqlTls(array $config, Connection $connection): array
    {
        if ($connection->tlsMode() !== Connection::TLS_MODE_REQUIRED) {
            return $config;
        }

        $paths = $this->pemStore->sync($connection);
        $options = [];

        foreach (['ca' => 'SSL_CA', 'cert' => 'SSL_CERT', 'key' => 'SSL_KEY'] as $kind => $attribute) {
            if (isset($paths[$kind])) {
                $options[$this->mysqlAttribute($attribute)] = $paths[$kind];
            }
        }

        if ($options === []) {
            $options[$this->mysqlAttribute('SSL_CIPHER')] = 'DEFAULT';
        }

        $options[$this->mysqlAttribute('SSL_VERIFY_SERVER_CERT')] = $connection->tlsFlag('verify_server_cert');

        $config['options'] = array_replace($config['options'] ?? [], $options);

        return $config;
    }

    /**
     * SQL Server (pdo_sqlsrv). Values are `true` / `false`: those are what the
     * Microsoft driver documents for Encrypt and TrustServerCertificate.
     * Laravel falls back to the dblib DSN, which has no Encrypt, when pdo_sqlsrv
     * is missing; that would be a silent plaintext login, so it is refused.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function withSqlsrvTls(array $config, Connection $connection): array
    {
        if ($connection->tlsMode() !== Connection::TLS_MODE_REQUIRED) {
            return $config;
        }

        if (! in_array('sqlsrv', $this->availablePdoDrivers(), true)) {
            throw new RuntimeException('This SQL Server connection requires TLS, which needs the pdo_sqlsrv extension; it is not installed.');
        }

        $config['encrypt'] = 'true';
        $config['trust_server_certificate'] = $connection->tlsFlag('trust_server_certificate') ? 'true' : 'false';

        return $config;
    }

    /** @return list<string> */
    protected function availablePdoDrivers(): array
    {
        return PDO::getAvailableDrivers();
    }

    private function mysqlAttribute(string $name): int
    {
        foreach (['Pdo\\Mysql::ATTR_'.$name, 'PDO::MYSQL_ATTR_'.$name] as $constant) {
            if (defined($constant)) {
                return constant($constant);
            }
        }

        throw new RuntimeException('The pdo_mysql extension is required for MySQL/MariaDB TLS options.');
    }

    private function probeQuery(DbDriver $driver): string
    {
        return match ($driver) {
            DbDriver::Pgsql, DbDriver::Mysql, DbDriver::Mariadb, DbDriver::Sqlite, DbDriver::Sqlsrv => 'select 1',
        };
    }
}
