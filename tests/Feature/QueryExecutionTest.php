<?php

use App\Enums\DbDriver;
use App\Enums\QueryRequestStatus;
use App\Models\AuditLog;
use App\Models\Connection;
use App\Models\MaskingRule;
use App\Models\QueryRequest;
use App\Models\Team;
use App\Models\User;
use App\Notifications\QueryRequestFinished;
use App\Services\Connections\DynamicConnectionFactory;
use App\Services\Execution\QueryExecutor;
use App\Services\Requests\RequestSubmissionService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/**
 * Creates a SQLite target database with sample data and a queued request against it.
 */
function executionSetup(string $preparedSql, array $overrides = []): array
{
    Storage::fake('local');

    $dbFile = tempnam(sys_get_temp_dir(), 'qp_target_');
    $pdo = new PDO('sqlite:'.$dbFile);
    $pdo->exec('CREATE TABLE customers (id INTEGER PRIMARY KEY, name TEXT, email TEXT, active INTEGER DEFAULT 1)');
    $pdo->exec("INSERT INTO customers (name, email) VALUES ('Ada Lovelace', 'ada@example.com'), ('Grace Hopper', 'grace@navy.mil'), ('Alan Turing', 'alan@bletchley.uk')");
    unset($pdo);

    $team = Team::factory()->create();
    $connection = Connection::factory()->sqlite($dbFile)->create(['team_id' => $team->id]);

    $request = QueryRequest::factory()->create(array_merge([
        'team_id' => $team->id,
        'connection_id' => $connection->id,
        'sql_original' => $preparedSql,
        'sql_prepared' => $preparedSql,
        'status' => QueryRequestStatus::Queued,
    ], $overrides));

    return [$request, $dbFile, $team];
}

afterEach(function () {
    foreach (glob(sys_get_temp_dir().'/qp_target_*') ?: [] as $file) {
        @unlink($file);
    }
});

test('a read request streams results to ndjson storage', function () {
    [$request] = executionSetup('SELECT id, name, email FROM customers ORDER BY id LIMIT 1000');

    app(QueryExecutor::class)->execute($request);

    $request->refresh();

    expect($request->status)->toBe(QueryRequestStatus::Completed)
        ->and($request->result_row_count)->toBe(3)
        ->and($request->result_columns)->toBe(['id', 'name', 'email'])
        ->and($request->duration_ms)->not->toBeNull();

    $lines = array_filter(explode("\n", Storage::disk('local')->get($request->result_path)));

    expect($lines)->toHaveCount(3)
        // New teams start with the default masking rules, so `email` is masked.
        ->and(json_decode($lines[0], true))->toBe([1, 'Ada Lovelace', 'a***@***.com']);
});

test('masking rules are applied before results hit storage', function () {
    [$request, , $team] = executionSetup('SELECT name, email FROM customers ORDER BY id LIMIT 10');

    // Start from an empty rule set so only the rule below can do the masking.
    $team->maskingRules()->delete();
    MaskingRule::factory()->create(['team_id' => $team->id]);

    app(QueryExecutor::class)->execute($request);

    $request->refresh();
    $content = Storage::disk('local')->get($request->result_path);

    expect($content)->not->toContain('ada@example.com')
        ->and($content)->toContain('a***@***.com')
        ->and($content)->toContain('Ada Lovelace');
});

test('a write request records affected rows', function () {
    [$request, $dbFile] = executionSetup('UPDATE customers SET active = 0 WHERE id > 1', ['type' => 'write']);

    app(QueryExecutor::class)->execute($request);

    $request->refresh();

    expect($request->status)->toBe(QueryRequestStatus::Completed)
        ->and($request->affected_rows)->toBe(2)
        ->and($request->result_path)->toBeNull();

    $pdo = new PDO('sqlite:'.$dbFile);
    expect((int) $pdo->query('SELECT count(*) FROM customers WHERE active = 0')->fetchColumn())->toBe(2);
});

test('a failing transaction rolls back completely', function () {
    $sql = "UPDATE customers SET active = 0 WHERE id = 1;\nUPDATE nonexistent_table SET x = 1 WHERE id = 1";
    [$request, $dbFile] = executionSetup($sql, ['type' => 'write', 'is_transaction' => true, 'statement_count' => 2]);

    app(QueryExecutor::class)->execute($request);

    $request->refresh();

    expect($request->status)->toBe(QueryRequestStatus::Failed)
        ->and($request->error_message)->toContain('nonexistent_table');

    $pdo = new PDO('sqlite:'.$dbFile);
    expect((int) $pdo->query('SELECT count(*) FROM customers WHERE active = 0')->fetchColumn())->toBe(0);
});

test('invalid sql marks the request failed with the error message', function () {
    [$request] = executionSetup('SELECT * FROM missing_table LIMIT 10');

    app(QueryExecutor::class)->execute($request);

    $request->refresh();

    expect($request->status)->toBe(QueryRequestStatus::Failed)
        ->and($request->error_message)->toContain('missing_table');
});

test('a failed query stores, audits and notifies a masked error message', function () {
    [$request] = executionSetup(
        "INSERT INTO customers (id, name, email) VALUES (1, 'Dup', 'dup@example.com')",
        ['type' => 'write'],
    );

    app(QueryExecutor::class)->execute($request);

    $request->refresh();
    $audit = AuditLog::where('query_request_id', $request->id)->where('action', 'request.execution_failed')->sole();
    $notification = $request->requester->notifications()->sole();

    expect($request->status)->toBe(QueryRequestStatus::Failed)
        ->and($request->error_message)->toContain('UNIQUE constraint failed')
        ->and($request->error_message)->not->toContain('dup@example.com')
        ->and($audit->metadata['error'])->toBe($request->error_message)
        ->and($notification->data['message'])->not->toContain('dup@example.com');
});

test("an auditor reads nothing of the statement from a failed query's message", function () {
    [$request, , $team] = executionSetup(
        "INSERT INTO customers (id, name) VALUES (1, 'orchid-lantern')",
        ['type' => 'write'],
    );
    $auditor = User::factory()->create();
    $team->users()->attach($auditor, ['role' => 'auditor']);

    app(QueryExecutor::class)->execute($request);

    expect($request->fresh()->error_message)->toBe('SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: customers.id')
        ->and(AuditLog::where('action', 'request.execution_failed')->sole()->metadata['error'])->not->toContain('orchid');

    $this->actingAs($auditor)->withSession(['current_team_id' => $team->id])
        ->get(route('requests.show', $request))
        ->assertSee('UNIQUE constraint failed')
        ->assertDontSee('orchid-lantern');
});

test('a column rule masks a failed write though only the statement names the column', function (string $column) {
    [$request, $dbFile, $team] = executionSetup(
        "INSERT INTO customers (name, {$column}) VALUES ('Dup', 'AB-7731')",
        ['type' => 'write'],
    );
    // The team has the default rules (`*token*` among them); `salary` is one it wrote itself.
    MaskingRule::create(['team_id' => $team->id, 'name' => 'Salaries', 'match_type' => 'column', 'pattern' => 'salary', 'strategy' => 'full']);
    $pdo = new PDO('sqlite:'.$dbFile);
    $pdo->exec("ALTER TABLE customers ADD COLUMN {$column} TEXT");
    $pdo->exec("CREATE TRIGGER refuse BEFORE INSERT ON customers BEGIN SELECT RAISE(ABORT, 'rejected value ''AB-7731'''); END");
    unset($pdo);

    app(QueryExecutor::class)->execute($request);

    expect($request->fresh()->error_message)->toEndWith("rejected value '*****'")
        ->and(AuditLog::where('action', 'request.execution_failed')->sole()->metadata['error'])->toBe($request->fresh()->error_message);
})->with(['account_token', 'salary']);

test('a failed query with no sensitive content keeps its readable error message', function () {
    [$request] = executionSetup('SELECT * FROM missing_table LIMIT 10');

    app(QueryExecutor::class)->execute($request);

    expect($request->fresh()->error_message)->toContain('no such table: missing_table');
});

test('execution notifies the requester on completion', function () {
    Notification::fake();

    [$request] = executionSetup('SELECT id FROM customers LIMIT 5');

    app(QueryExecutor::class)->execute($request);

    Notification::assertSentTo(
        $request->requester,
        QueryRequestFinished::class,
    );
});

test('requests in a final state are not re-executed', function () {
    [$request] = executionSetup('SELECT id FROM customers LIMIT 5', ['status' => QueryRequestStatus::Completed]);

    app(QueryExecutor::class)->execute($request);

    expect($request->fresh()->result_path)->toBeNull();
});

test('a publicly visible result disk is refused instead of publishing rows', function () {
    [$request] = executionSetup('SELECT id, name FROM customers ORDER BY id LIMIT 10');

    Storage::fake('public');
    config()->set('queryproxy.result_disk', 'public');

    app(QueryExecutor::class)->execute($request);

    $request->refresh();

    expect($request->status)->toBe(QueryRequestStatus::Failed)
        ->and($request->result_path)->toBeNull()
        ->and($request->error_message)->toContain('publicly visible')
        ->and($request->error_message)->toContain('QUERYPROXY_RESULT_DISK')
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

test('a custom disk declared public is refused as well', function () {
    [$request] = executionSetup('SELECT id, name FROM customers ORDER BY id LIMIT 10');

    Storage::fake('exports');
    config()->set('filesystems.disks.exports.visibility', 'public');
    config()->set('queryproxy.result_disk', 'exports');

    app(QueryExecutor::class)->execute($request);

    expect($request->fresh()->status)->toBe(QueryRequestStatus::Failed)
        ->and(Storage::disk('exports')->allFiles())->toBe([]);
});

/**
 * Turns the request's target into a MySQL / MariaDB connection whose session
 * reports $sqlMode: the configured connection answers the sql_mode read with
 * that value and runs everything else against the SQLite target file, so a
 * statement that reaches the database leaves a trace there.
 *
 * The session's default database ("SELECT DATABASE()") is answered the same
 * way: $defaultDatabase holds the value the server reports, wrapped in an
 * array so that NULL (no default database selected) can be told from the
 * 'app' default, or a Throwable to raise instead.
 *
 * @param  array{0: string|null}|Throwable  $defaultDatabase
 */
function fakeMysqlSession(QueryRequest $request, string $dbFile, DbDriver $driver, string|Throwable $sqlMode, array|Throwable $defaultDatabase = ['app']): void
{
    $request->connection->forceFill(['driver' => $driver])->save();

    DB::extend('fake_mysql_session', function (array $config, string $name) use ($sqlMode, $defaultDatabase) {
        // MySQL's unbuffered-fetch attribute does not exist on SQLite; accept it.
        $pdo = new class('sqlite:'.$config['database']) extends PDO
        {
            public function setAttribute(int $attribute, mixed $value): bool
            {
                return $attribute === 1000 ? true : parent::setAttribute($attribute, $value);
            }
        };

        // Named, so that DB::listen can tell the target's statements apart.
        return new class($pdo, $config['database'], '', $config + ['name' => $name], $sqlMode, $defaultDatabase) extends SQLiteConnection
        {
            public function __construct($pdo, $database, $tablePrefix, $config, private string|Throwable $sqlMode, private array|Throwable $defaultDatabase)
            {
                parent::__construct($pdo, $database, $tablePrefix, $config);
            }

            // SQLite does not understand the SET statements the executor issues
            // for MySQL / MariaDB; swallow them but still report them to
            // DB::listen so tests can assert on them.
            public function unprepared($query)
            {
                if (str_starts_with($query, 'SET ')) {
                    $this->event(new QueryExecuted($query, [], 0, $this));

                    return true;
                }

                return parent::unprepared($query);
            }

            public function scalar($query, $bindings = [], $useReadPdo = true)
            {
                if ($query === 'SELECT DATABASE()') {
                    if ($this->defaultDatabase instanceof Throwable) {
                        throw $this->defaultDatabase;
                    }

                    return $this->defaultDatabase[0];
                }

                if ($query !== 'SELECT @@SESSION.sql_mode') {
                    return parent::scalar($query, $bindings, $useReadPdo);
                }

                if ($this->sqlMode instanceof Throwable) {
                    throw $this->sqlMode;
                }

                return $this->sqlMode;
            }
        };
    });

    test()->partialMock(DynamicConnectionFactory::class, function ($mock) use ($dbFile) {
        $mock->shouldReceive('configure')->andReturnUsing(function ($connection) use ($dbFile) {
            $name = 'queryproxy_target_'.$connection->id;

            config(["database.connections.{$name}" => [
                'driver' => 'fake_mysql_session',
                'database' => $dbFile,
                'prefix' => '',
            ]]);

            return $name;
        });

        $mock->shouldReceive('configureRead')->andReturnUsing(function ($connection) use ($dbFile) {
            $name = 'queryproxy_target_'.$connection->id.'_read';

            config(["database.connections.{$name}" => [
                'driver' => 'fake_mysql_session',
                'database' => $dbFile,
                'prefix' => '',
            ]]);

            return $name;
        });
    });
}

test('a MySQL / MariaDB session whose sql_mode changes quoting is refused before the SQL runs', function (DbDriver $driver, string $sqlMode, string $flag) {
    [$request, $dbFile] = executionSetup('UPDATE customers SET active = 0 WHERE id > 1', ['type' => 'write']);
    fakeMysqlSession($request, $dbFile, $driver, $sqlMode);

    app(QueryExecutor::class)->execute($request);

    $request->refresh();

    expect($request->status)->toBe(QueryRequestStatus::Failed)
        ->and($request->error_message)->toContain($flag)
        ->and($request->error_message)->toContain('sql_mode')
        ->and($request->error_message)->toContain($driver->label())
        // The connection overrides the session's sql_mode when it connects, so
        // the message must not send the operator to the server defaults.
        ->and($request->error_message)->toContain('applied after connecting')
        ->and($request->error_message)->not->toContain('Remove ')
        ->and($request->affected_rows)->toBeNull();

    $pdo = new PDO('sqlite:'.$dbFile);
    expect((int) $pdo->query('SELECT count(*) FROM customers WHERE active = 0')->fetchColumn())->toBe(0);
})->with([
    'mysql, ANSI_QUOTES' => [DbDriver::Mysql, 'ONLY_FULL_GROUP_BY,ANSI_QUOTES,STRICT_TRANS_TABLES', 'ANSI_QUOTES'],
    'mariadb, ANSI_QUOTES alone' => [DbDriver::Mariadb, 'ANSI_QUOTES', 'ANSI_QUOTES'],
    'mysql, NO_BACKSLASH_ESCAPES in lower case' => [DbDriver::Mysql, 'strict_trans_tables,no_backslash_escapes', 'NO_BACKSLASH_ESCAPES'],
    'mariadb, both flags' => [DbDriver::Mariadb, 'NO_BACKSLASH_ESCAPES,ANSI_QUOTES', 'NO_BACKSLASH_ESCAPES and ANSI_QUOTES'],
    'mysql, ANSI combination mode expanded by the server' => [DbDriver::Mysql, 'REAL_AS_FLOAT,PIPES_AS_CONCAT,ANSI_QUOTES,IGNORE_SPACE,ONLY_FULL_GROUP_BY,ANSI', 'ANSI_QUOTES'],
]);

test('a session whose sql_mode cannot be read is refused before the SQL runs', function () {
    [$request, $dbFile] = executionSetup('UPDATE customers SET active = 0 WHERE id > 1', ['type' => 'write']);
    fakeMysqlSession($request, $dbFile, DbDriver::Mariadb, new RuntimeException('sql_mode read failed'));

    app(QueryExecutor::class)->execute($request);

    $request->refresh();

    expect($request->status)->toBe(QueryRequestStatus::Failed)
        ->and($request->affected_rows)->toBeNull();

    $pdo = new PDO('sqlite:'.$dbFile);
    expect((int) $pdo->query('SELECT count(*) FROM customers WHERE active = 0')->fetchColumn())->toBe(0);
});

test('a read on a refused session writes no result file', function () {
    [$request, $dbFile] = executionSetup('SELECT id, name FROM customers ORDER BY id LIMIT 10');
    fakeMysqlSession($request, $dbFile, DbDriver::Mysql, 'ANSI_QUOTES');

    app(QueryExecutor::class)->execute($request);

    $request->refresh();

    expect($request->status)->toBe(QueryRequestStatus::Failed)
        ->and($request->result_path)->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

test('a MySQL / MariaDB session in the default quoting mode runs the request', function (DbDriver $driver, string $sqlMode) {
    [$request, $dbFile] = executionSetup('UPDATE customers SET active = 0 WHERE id > 1', ['type' => 'write']);
    fakeMysqlSession($request, $dbFile, $driver, $sqlMode);

    app(QueryExecutor::class)->execute($request);

    $request->refresh();

    expect($request->status)->toBe(QueryRequestStatus::Completed)
        ->and($request->affected_rows)->toBe(2);
})->with([
    'mysql, Laravel strict mode' => [DbDriver::Mysql, 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'],
    'mariadb, empty mode' => [DbDriver::Mariadb, ''],
    'mysql, a flag that only looks similar' => [DbDriver::Mysql, 'ANSI_QUOTES_X,NO_BACKSLASH_ESCAPES_LEGACY'],
]);

test('drivers without a quoting sql_mode are not asked for one', function () {
    [$request] = executionSetup('SELECT id FROM customers LIMIT 5');

    DB::listen(function ($query) {
        expect($query->sql)->not->toContain('sql_mode');
    });

    app(QueryExecutor::class)->execute($request);

    expect($request->fresh()->status)->toBe(QueryRequestStatus::Completed);
});

test('a write on a MySQL / MariaDB session whose default database is the system schema is refused before the SQL runs', function (DbDriver $driver, string $defaultDatabase) {
    [$request, $dbFile] = executionSetup('UPDATE customers SET active = 0 WHERE id > 1', ['type' => 'write']);
    fakeMysqlSession($request, $dbFile, $driver, 'STRICT_TRANS_TABLES', [$defaultDatabase]);

    $sent = [];
    DB::listen(function ($query) use (&$sent) {
        // Only what reaches the target server counts, not the app's own queries.
        if (str_starts_with($query->connectionName, 'queryproxy_target_')) {
            $sent[] = $query->sql;
        }
    });

    app(QueryExecutor::class)->execute($request);

    $request->refresh();

    expect($request->status)->toBe(QueryRequestStatus::Failed)
        ->and($request->error_message)->toContain('default database')
        ->and($request->error_message)->toContain($driver->label())
        ->and($request->affected_rows)->toBeNull()
        ->and($sent)->toBe([]);

    $pdo = new PDO('sqlite:'.$dbFile);
    expect((int) $pdo->query('SELECT count(*) FROM customers WHERE active = 0')->fetchColumn())->toBe(0);
})->with([
    'mysql, lower case' => [DbDriver::Mysql, 'mysql'],
    'mariadb, lower case' => [DbDriver::Mariadb, 'mysql'],
    'mysql, mixed case' => [DbDriver::Mysql, 'MySQL'],
    'mariadb, upper case' => [DbDriver::Mariadb, 'MYSQL'],
]);

test('a read on a MySQL / MariaDB session whose default database is the system schema still runs', function (DbDriver $driver) {
    [$request, $dbFile] = executionSetup('SELECT id, name FROM customers ORDER BY id LIMIT 10');
    fakeMysqlSession($request, $dbFile, $driver, 'STRICT_TRANS_TABLES', ['mysql']);

    app(QueryExecutor::class)->execute($request);

    $request->refresh();

    expect($request->status)->toBe(QueryRequestStatus::Completed)
        ->and($request->result_row_count)->toBe(3);
})->with([
    'mysql' => [DbDriver::Mysql],
    'mariadb' => [DbDriver::Mariadb],
]);

test('a write runs when the default database is an application database or none is selected', function (DbDriver $driver, ?string $defaultDatabase) {
    [$request, $dbFile] = executionSetup('UPDATE customers SET active = 0 WHERE id > 1', ['type' => 'write']);
    fakeMysqlSession($request, $dbFile, $driver, 'STRICT_TRANS_TABLES', [$defaultDatabase]);

    app(QueryExecutor::class)->execute($request);

    $request->refresh();

    expect($request->status)->toBe(QueryRequestStatus::Completed)
        ->and($request->affected_rows)->toBe(2);
})->with([
    'mysql, app' => [DbDriver::Mysql, 'app'],
    'mariadb, app' => [DbDriver::Mariadb, 'app'],
    'mysql, a name that only contains mysql' => [DbDriver::Mysql, 'mysql_app'],
    'mariadb, a name that only contains mysql' => [DbDriver::Mariadb, 'app_mysql'],
    'mysql, no default database (NULL)' => [DbDriver::Mysql, null],
    'mariadb, no default database (NULL)' => [DbDriver::Mariadb, null],
]);

test('a write whose default database cannot be read is refused before the SQL runs', function () {
    [$request, $dbFile] = executionSetup('UPDATE customers SET active = 0 WHERE id > 1', ['type' => 'write']);
    fakeMysqlSession($request, $dbFile, DbDriver::Mysql, 'STRICT_TRANS_TABLES', new RuntimeException('DATABASE() failed'));

    app(QueryExecutor::class)->execute($request);

    $request->refresh();

    expect($request->status)->toBe(QueryRequestStatus::Failed)
        ->and($request->affected_rows)->toBeNull();

    $pdo = new PDO('sqlite:'.$dbFile);
    expect((int) $pdo->query('SELECT count(*) FROM customers WHERE active = 0')->fetchColumn())->toBe(0);
});

test('drivers other than MySQL / MariaDB are not asked for a default database', function () {
    [$request] = executionSetup('UPDATE customers SET active = 0 WHERE id > 1', ['type' => 'write']);

    DB::listen(function ($query) {
        expect($query->sql)->not->toContain('DATABASE()');
    });

    app(QueryExecutor::class)->execute($request);

    expect($request->fresh()->status)->toBe(QueryRequestStatus::Completed);
});

test('a segment that holds only an executable comment never reaches the server', function (string $sql) {
    [$request, $dbFile] = executionSetup($sql, ['type' => 'write']);
    // Executable comments are MySQL / MariaDB syntax; the guard refuses some of them for a SQLite target.
    fakeMysqlSession($request, $dbFile, DbDriver::Mysql, 'STRICT_TRANS_TABLES');

    $sent = [];
    DB::listen(function ($query) use (&$sent) {
        // Only what reaches the target server counts, not the app's own queries or the session limits.
        if (str_starts_with($query->connectionName, 'queryproxy_target_') && ! str_starts_with($query->sql, 'SET ')) {
            $sent[] = $query->sql;
        }
    });

    app(QueryExecutor::class)->execute($request);

    $request->refresh();

    expect($request->status)->toBe(QueryRequestStatus::Completed, (string) $request->error_message)
        ->and($request->affected_rows)->toBe(2)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->toStartWith('UPDATE customers');

    $pdo = new PDO('sqlite:'.$dbFile);
    expect((int) $pdo->query('SELECT count(*) FROM customers')->fetchColumn())->toBe(3);
})->with([
    '/*! */ after the statement' => ['UPDATE customers SET active = 0 WHERE id > 1; /*! DROP TABLE customers */'],
    '/*!50000 */ after the statement' => ['UPDATE customers SET active = 0 WHERE id > 1; /*!50000 DROP TABLE customers */;'],
    '/*M! */ before the statement' => ['/*M! DROP TABLE customers */; UPDATE customers SET active = 0 WHERE id > 1'],
    '/*! */ between a statement and an empty one' => ['UPDATE customers SET active = 0 WHERE id > 1; /*!40101 SET @x = 1 */; ;'],
]);

/**
 * A write request stored as approved although the current guard would not
 * accept it: what a request submitted to an older release can look like.
 */
function staleApprovalSetup(string $sql, DbDriver $driver, array $overrides = []): array
{
    [$request, $dbFile] = executionSetup($sql, $overrides + ['type' => 'write']);
    $request->connection->forceFill(['driver' => $driver])->save();

    return [$request, $dbFile];
}

test('an approved write request the current guard refuses is not run', function (string $sql, DbDriver $driver, array $overrides, string $reason) {
    [$request, $dbFile] = staleApprovalSetup($sql, $driver, $overrides);

    // Nothing may reach the target: the connection is not even configured.
    $this->partialMock(DynamicConnectionFactory::class, fn ($mock) => $mock->shouldNotReceive('configure', 'configureRead'));
    $before = hash_file('sha256', $dbFile);

    app(QueryExecutor::class)->execute($request);

    $request->refresh();
    $audit = AuditLog::where('query_request_id', $request->id)->where('action', 'request.execution_failed')->sole();

    expect($request->status)->toBe(QueryRequestStatus::Failed)
        ->and($request->error_message)->toContain('current SQL guard refuses')
        ->and($request->error_message)->toContain($reason)
        ->and($request->error_message)->toContain('Submit the request again')
        ->and($request->error_message)->not->toContain('customers')
        ->and($request->affected_rows)->toBeNull()
        ->and($audit->metadata['error'])->toBe($request->error_message)
        ->and($audit->metadata['refused_by'])->toBe('guard')
        ->and(hash_file('sha256', $dbFile))->toBe($before);
})->with([
    'a DELETE without a WHERE clause' => [
        'DELETE FROM customers', DbDriver::Sqlite, [], 'DELETE without a WHERE clause',
    ],
    'a privilege change' => [
        'GRANT SELECT ON customers TO intern', DbDriver::Pgsql, [], 'GRANT',
    ],
    'a NUL byte' => [
        "DELETE FROM customers\0 WHERE id = 1", DbDriver::Pgsql, [], 'NUL byte',
    ],
    'a NUL byte on a SQLite target' => [
        "DELETE FROM customers\0 WHERE id = 1", DbDriver::Sqlite, [], 'SQL must not contain a NUL byte',
    ],
    // One statement to the old guard, which did not read dollar quotes: the
    // second one sat inside what it took for a string.
    'a statement that was hidden in a single write' => [
        'UPDATE customers SET name = $a$\'$a$ WHERE id = 1; DELETE FROM customers WHERE id = 2; --\'',
        DbDriver::Pgsql, [], 'Multiple statements must be wrapped',
    ],
    'a statement that was hidden inside a transaction' => [
        'UPDATE customers SET name = $a$\'$a$ WHERE id = 1; DELETE FROM customers WHERE id = 2; --\'',
        DbDriver::Pgsql, ['is_transaction' => true], 'approved was 1, but the SQL now reads as 2',
    ],
    'DDL approved as a data change' => [
        'ALTER TABLE customers ADD COLUMN note TEXT', DbDriver::Sqlite, [], 'now reads as doing so (DDL)',
    ],
    'a data change approved as DDL' => [
        'UPDATE customers SET active = 0 WHERE id = 1', DbDriver::Sqlite, ['is_ddl' => true], 'now reads as not doing so',
    ],
    'a read approved as a write' => [
        'SELECT id FROM customers LIMIT 5', DbDriver::Sqlite, [], 'approved as a write request, but the SQL now reads as a read request',
    ],
    // Not a single statement, so it takes the write path although it is labelled a read.
    'two statements labelled as one read' => [
        'SELECT id FROM customers LIMIT 5; SELECT name FROM customers LIMIT 5', DbDriver::Sqlite, ['type' => 'read'], 'Multiple statements must be wrapped',
    ],
]);

test('an accepted write request still runs as it was approved', function (string $sql, int $affected) {
    $submitted = submittedRequest($sql);

    app(QueryExecutor::class)->execute($submitted);

    $submitted->refresh();

    expect($submitted->status)->toBe(QueryRequestStatus::Completed, (string) $submitted->error_message)
        ->and($submitted->affected_rows)->toBe($affected);
})->with([
    'a single statement' => ['UPDATE customers SET active = 0 WHERE id > 1', 2],
    'a transaction of several statements' => [
        "BEGIN; UPDATE customers SET active = 0 WHERE id = 1; INSERT INTO customers (name) VALUES ('a;b'); UPDATE customers SET active = 0 WHERE id > 2; COMMIT;", 4,
    ],
    'a transaction of one statement' => ['BEGIN; UPDATE customers SET active = 0 WHERE id = 1; COMMIT;', 1],
    'a line comment before each ";"' => [
        "BEGIN; UPDATE customers SET active = 0 WHERE id = 1 -- first\n; UPDATE customers SET active = 0 WHERE id = 2 -- second\n; COMMIT;", 2,
    ],
    'DDL' => ['BEGIN; ALTER TABLE customers ADD COLUMN note TEXT; UPDATE customers SET note = name WHERE id = 1; COMMIT;', 1],
]);

test('an approved read request the current guard refuses is not run', function (string $sql, DbDriver $driver, string $reason) {
    [$request, $dbFile] = staleApprovalSetup($sql, $driver, ['type' => 'read']);

    // Nothing may reach the target: neither identity is even configured.
    $this->partialMock(DynamicConnectionFactory::class, fn ($mock) => $mock->shouldNotReceive('configure', 'configureRead'));
    $before = hash_file('sha256', $dbFile);

    app(QueryExecutor::class)->execute($request);

    $request->refresh();
    $audit = AuditLog::where('query_request_id', $request->id)->where('action', 'request.execution_failed')->sole();

    expect($request->status)->toBe(QueryRequestStatus::Failed)
        ->and($request->error_message)->toContain('current SQL guard refuses')
        ->and($request->error_message)->toContain($reason)
        ->and($request->error_message)->toContain('Submit the request again')
        ->and($request->error_message)->not->toContain('customers')
        ->and($request->result_path)->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and($audit->metadata['refused_by'])->toBe('guard')
        ->and(hash_file('sha256', $dbFile))->toBe($before);
})->with([
    'a server-side file function' => ["SELECT pg_read_file('customers.conf')", DbDriver::Pgsql, 'pg_read_file()'],
    'a function that controls other sessions' => ['SELECT pg_terminate_backend(1)', DbDriver::Pgsql, 'pg_terminate_backend()'],
    'a NUL byte' => ["SELECT id FROM customers\0 WHERE id = 1", DbDriver::Pgsql, 'NUL byte'],
    'a NUL byte on a SQLite target' => ["SELECT id FROM customers\0 WHERE id = 1", DbDriver::Sqlite, 'SQL must not contain a NUL byte'],
    'code loading' => ["SELECT load_extension('customers')", DbDriver::Sqlite, 'load_extension()'],
]);

/**
 * Submits $sql through the service as a developer of the target's team and
 * queues it: a request with exactly the fields a real submission stores.
 */
function submittedRequest(string $sql): QueryRequest
{
    [$request, , $team] = executionSetup('SELECT 1');

    $developer = User::factory()->create();
    $team->users()->attach($developer, ['role' => 'developer']);
    $request->connection->grantedUsers()->attach($developer);

    $submitted = app(RequestSubmissionService::class)->submit($developer, $request->connection, $sql, null);
    $submitted->update(['status' => QueryRequestStatus::Queued]);

    return $submitted;
}

test('a read with the LIMIT the guard added or clamped still runs', function (string $sql, int $rows) {
    $request = submittedRequest($sql);

    expect($request->sql_prepared)->toContain('LIMIT');

    app(QueryExecutor::class)->execute($request);

    $request->refresh();

    expect($request->status)->toBe(QueryRequestStatus::Completed, (string) $request->error_message)
        ->and($request->result_row_count)->toBe($rows);
})->with([
    'no limit of its own' => ['SELECT id FROM customers', 3],
    'its own limit' => ['SELECT id FROM customers LIMIT 2', 2],
    'a limit above the ceiling' => ['SELECT id FROM customers LIMIT 999999', 3],
    'an offset' => ['SELECT id FROM customers LIMIT 5 OFFSET 1', 2],
    'ending in a line comment' => ['SELECT id FROM customers -- all of them', 3],
    'a CTE and a set operator' => ['WITH c AS (SELECT id FROM customers) SELECT id FROM c UNION SELECT id FROM c', 3],
    'inside a transaction' => ['BEGIN; SELECT id FROM customers; COMMIT;', 3],
]);

test('a row ceiling lowered after the submission truncates the read instead of refusing it', function () {
    $request = submittedRequest('SELECT id FROM customers');
    config()->set('queryproxy.select_hard_limit', 2);

    app(QueryExecutor::class)->execute($request);

    $request->refresh();

    expect($request->status)->toBe(QueryRequestStatus::Completed, (string) $request->error_message)
        ->and($request->result_row_count)->toBe(2)
        ->and($request->result_truncated)->toBeTrue();
});

// The guard quotes the token a SQL Server batch stops making sense at. The
// refusal is stored on the request and in the audit trail, both readable by
// people who may not see the literals of the SQL.
test('the refusal of a SQL Server batch quotes nothing out of the SQL', function (string $sql, string $reason) {
    [$request] = staleApprovalSetup($sql, DbDriver::Sqlsrv);
    $this->partialMock(DynamicConnectionFactory::class, fn ($mock) => $mock->shouldNotReceive('configure', 'configureRead'));

    app(QueryExecutor::class)->execute($request);

    $request->refresh();
    $audit = AuditLog::where('query_request_id', $request->id)->where('action', 'request.execution_failed')->sole();

    expect($request->status)->toBe(QueryRequestStatus::Failed)
        ->and($request->error_message)->toContain($reason)
        ->and($request->error_message)->toContain('where the statements of this SQL Server batch end')
        ->and($request->error_message)->not->toContain('hidden')
        ->and($audit->metadata['error'])->toBe($request->error_message);
})->with([
    'a literal where a statement is expected' => [
        "BEGIN UPDATE customers SET active = 0 WHERE id = 1 END 'hidden-value'", 'expects a statement before ? and cannot tell',
    ],
    'a literal holding quotes and a line break' => [
        "BEGIN UPDATE customers SET active = 0 WHERE id = 1 END 'hidden \"quoted\"\nhidden'", 'expects a statement before ? and cannot tell',
    ],
    'an unknown token' => [
        "SELECT U&\"pg!005fterminate!005fbackend\" UESCAPE 'hidden-value'(123)", '? is not a statement QueryProxy knows',
    ],
    // The whole token goes, even when it spells the other message's wording.
    'a literal that repeats the wording of the refusal' => [
        "BEGIN UPDATE customers SET active = 0 WHERE id = 1 END 'hidden\" is not a statement QueryProxy knows hidden'",
        'expects a statement before ? and cannot tell',
    ],
]);

test('the quoted advice of the guard stays readable in a SQL Server refusal', function () {
    [$request] = staleApprovalSetup('UPDATE customers SET active = 0 WHERE id = 1 --hidden', DbDriver::Sqlsrv);
    $this->partialMock(DynamicConnectionFactory::class, fn ($mock) => $mock->shouldNotReceive('configure', 'configureRead'));

    app(QueryExecutor::class)->execute($request);

    expect($request->fresh()->error_message)
        ->toContain('Reason: "--" not followed by a space is not allowed through QueryProxy')
        ->toContain('Write "-- " for a comment.')
        ->not->toContain('hidden');
});
