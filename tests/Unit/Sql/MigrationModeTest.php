<?php

use App\Enums\DbDriver;
use App\Enums\GuardRule;
use App\Enums\MigrationTxMode;
use App\Enums\StatementType;
use App\Services\Sql\MigrationInspectionResult;
use App\Services\Sql\SqlInspector;

function inspectMigration(string $sql, DbDriver $driver = DbDriver::Pgsql): MigrationInspectionResult
{
    return app(SqlInspector::class)->inspectMigration($sql, $driver);
}

test('migration mode accepts several statements without a transaction block and lists them', function () {
    $result = inspectMigration("ALTER TABLE users ADD COLUMN age int;\nCREATE INDEX users_age_idx ON users (age);");

    expect($result->passes())->toBeTrue()
        ->and($result->statements)->toHaveCount(2)
        ->and($result->preparedStatements())->toBe([
            'ALTER TABLE users ADD COLUMN age int',
            'CREATE INDEX users_age_idx ON users (age)',
        ])
        ->and($result->type())->toBe(StatementType::Write)
        ->and($result->hasDdl())->toBeTrue();
});

test('the same script as a request still needs a transaction block', function () {
    $result = app(SqlInspector::class)->inspect('ALTER TABLE users ADD COLUMN age int; ALTER TABLE users ADD COLUMN city text', DbDriver::Pgsql);

    expect($result->passes())->toBeFalse();
});

test('two ALTER TABLE statements are transactional on pgsql and per statement on mysql', function (DbDriver $driver, MigrationTxMode $mode) {
    $result = inspectMigration('ALTER TABLE users ADD COLUMN age int; ALTER TABLE users ADD COLUMN city varchar(40)', $driver);

    expect($result->passes())->toBeTrue()
        ->and($result->txMode)->toBe($mode)
        ->and($result->statements)->toHaveCount(2);
})->with([
    'pgsql' => [DbDriver::Pgsql, MigrationTxMode::Transactional],
    'mysql' => [DbDriver::Mysql, MigrationTxMode::PerStatement],
    'mariadb' => [DbDriver::Mariadb, MigrationTxMode::PerStatement],
]);

test('a single statement migration gets the mode of its driver', function () {
    expect(inspectMigration('CREATE TABLE t (id int)')->txMode)->toBe(MigrationTxMode::Transactional)
        ->and(inspectMigration('CREATE TABLE t (id int)', DbDriver::Mysql)->txMode)->toBe(MigrationTxMode::PerStatement);
});

test('transaction control is refused in a migration', function (string $sql) {
    foreach ([DbDriver::Pgsql, DbDriver::Mysql] as $driver) {
        $result = inspectMigration($sql, $driver);

        expect($result->passes())->toBeFalse("let through on {$driver->value}: {$sql}")
            ->and($result->txMode)->toBeNull()
            ->and(implode("\n", $result->violations))->toContain('not allowed in a migration');
    }
})->with([
    'begin wrapper' => ['BEGIN; ALTER TABLE users ADD COLUMN age int; COMMIT;'],
    'begin only' => ['BEGIN; ALTER TABLE users ADD COLUMN age int'],
    'commit only' => ['ALTER TABLE users ADD COLUMN age int; COMMIT'],
    'start transaction' => ['START TRANSACTION; ALTER TABLE users ADD COLUMN age int'],
    'begin work' => ['BEGIN WORK; ALTER TABLE users ADD COLUMN age int'],
    'end' => ['ALTER TABLE users ADD COLUMN age int; END'],
    'rollback' => ['ALTER TABLE users ADD COLUMN age int; ROLLBACK'],
    'abort' => ['ALTER TABLE users ADD COLUMN age int; ABORT'],
    'savepoint' => ['ALTER TABLE users ADD COLUMN age int; SAVEPOINT a'],
    'release savepoint' => ['ALTER TABLE users ADD COLUMN age int; RELEASE SAVEPOINT a'],
    'set transaction' => ['SET TRANSACTION ISOLATION LEVEL SERIALIZABLE; ALTER TABLE users ADD COLUMN age int'],
    'set session transaction' => ['SET SESSION TRANSACTION READ ONLY; ALTER TABLE users ADD COLUMN age int'],
    'set autocommit' => ['SET autocommit = 0; ALTER TABLE users ADD COLUMN age int'],
    'set session autocommit' => ['SET SESSION autocommit = 0; ALTER TABLE users ADD COLUMN age int'],
    'set @@autocommit' => ['SET @@autocommit = 0; ALTER TABLE users ADD COLUMN age int'],
    'set @@local.autocommit' => ['SET @@local.autocommit = 0; INSERT INTO t (a) VALUES (1)'],
    'set @@session.autocommit' => ['SET @@session.autocommit = 0; INSERT INTO t (a) VALUES (1)'],
    'set @@global.autocommit' => ['SET @@global.autocommit = 0; INSERT INTO t (a) VALUES (1)'],
    'set @@ with spaces' => ['SET @@ local . autocommit = 0; INSERT INTO t (a) VALUES (1)'],
    'quoted name' => ['SET `autocommit` = 0; INSERT INTO t (a) VALUES (1)'],
    'quoted name with scope' => ['SET SESSION `autocommit` = 0; INSERT INTO t (a) VALUES (1)'],
    'quoted name behind @@' => ['SET @@session.`autocommit` = 0; INSERT INTO t (a) VALUES (1)'],
    'double quoted name' => ['SET "autocommit" = 0; INSERT INTO t (a) VALUES (1)'],
    'second assignment' => ['SET sql_safe_updates = 1, autocommit = 0; INSERT INTO t (a) VALUES (1)'],
    'second assignment with scope' => ['SET SESSION sql_safe_updates=0, SESSION autocommit=0; INSERT INTO t (a) VALUES (1)'],
    'second assignment @@' => ['SET sql_safe_updates = 1, @@local.autocommit = 0; INSERT INTO t (a) VALUES (1)'],
    'assignment with :=' => ['SET autocommit := 0; INSERT INTO t (a) VALUES (1)'],
    'set statement for' => ['SET STATEMENT autocommit = 0 FOR INSERT INTO t (a) VALUES (1)'],
    'mixed case' => ['sEt AutoCommit = 0; INSERT INTO t (a) VALUES (1)'],
    'comment between' => ["SET /* x */ autocommit /* y */ = 0;\nINSERT INTO t (a) VALUES (1)"],
    'lowercase and comment' => ["alter table users add column age int;\n/* x */ commit;"],
]);

test('a user variable or a column that is only named autocommit is not transaction control', function () {
    $result = inspectMigration('SET @autocommit = 0; UPDATE t SET autocommit = 1 WHERE id = 1', DbDriver::Mysql);

    expect($result->passes())->toBeTrue();
});

test('a transaction control keyword inside a literal or a comment is not transaction control', function () {
    $result = inspectMigration("UPDATE t SET note = 'commit; begin' WHERE id = 1; -- COMMIT;\nUPDATE t SET note = 'x' WHERE id = 2;");

    expect($result->passes())->toBeTrue()
        ->and($result->statements)->toHaveCount(2);
});

test('an UPDATE or DELETE without WHERE is refused in migration mode too', function (string $sql) {
    foreach ([DbDriver::Pgsql, DbDriver::Mysql] as $driver) {
        $result = inspectMigration($sql, $driver);

        expect($result->passes())->toBeFalse()
            ->and(implode("\n", $result->violations))->toContain('without a WHERE clause');
    }
})->with([
    'update' => ['ALTER TABLE users ADD COLUMN age int; UPDATE users SET age = 0'],
    'delete' => ['DELETE FROM users'],
]);

test('an always-true WHERE is refused in migration mode too', function () {
    $result = inspectMigration('UPDATE users SET age = 0 WHERE 1 = 1');

    expect($result->passes())->toBeFalse()
        ->and(implode("\n", $result->violations))->toContain('always-true WHERE clause');
});

test('the other guard rules apply in migration mode', function (string $sql, string $needle) {
    $result = inspectMigration("ALTER TABLE users ADD COLUMN age int; {$sql}");

    expect($result->passes())->toBeFalse()
        ->and($result->txMode)->toBeNull()
        ->and(implode("\n", $result->violations))->toContain($needle);
})->with([
    'grant' => ['GRANT ALL ON users TO bob', 'GRANT'],
    'create role' => ['CREATE ROLE bob', 'role management'],
    'copy' => ["COPY users TO '/tmp/x'", 'COPY'],
    'alter system' => ['ALTER SYSTEM SET work_mem = 1', 'ALTER SYSTEM'],
    'drop database' => ['DROP DATABASE prod', 'DROP DATABASE'],
]);

test('a single CREATE INDEX CONCURRENTLY is a non transactional migration', function (string $sql) {
    $result = inspectMigration($sql);

    expect($result->passes())->toBeTrue()
        ->and($result->txMode)->toBe(MigrationTxMode::NonTransactional)
        ->and($result->statements)->toHaveCount(1);
})->with([
    'plain' => ['CREATE INDEX CONCURRENTLY users_age_idx ON users (age)'],
    'unique' => ['CREATE UNIQUE INDEX CONCURRENTLY users_email_idx ON users (email)'],
    'if not exists' => ['create index concurrently if not exists users_age_idx on users (age);'],
    'drop' => ['DROP INDEX CONCURRENTLY users_age_idx'],
    'reindex' => ['REINDEX INDEX CONCURRENTLY users_age_idx'],
    'reindex table' => ['REINDEX (VERBOSE) TABLE CONCURRENTLY users'],
    'reindex database' => ['REINDEX DATABASE app'],
    'reindex schema' => ['REINDEX SCHEMA public'],
    'vacuum' => ['VACUUM users'],
    'discard all' => ['DISCARD ALL'],
    'vacuum full' => ['VACUUM (FULL, ANALYZE) users'],
    'create database' => ['CREATE DATABASE other'],
    'create tablespace' => ["CREATE TABLESPACE fast LOCATION '/data/fast'"],
    'cluster' => ['CLUSTER'],
    'detach concurrently' => ['ALTER TABLE events DETACH PARTITION events_old CONCURRENTLY'],
]);

test('CREATE INDEX CONCURRENTLY mixed with ALTER TABLE is refused', function (string $sql) {
    $result = inspectMigration($sql);

    expect($result->passes())->toBeFalse()
        ->and($result->txMode)->toBeNull()
        ->and(implode("\n", $result->violations))->toContain('CREATE INDEX CONCURRENTLY cannot run inside a transaction block')
        ->and(implode("\n", $result->violations))->toContain('separate migration');
})->with([
    'index first' => ['CREATE INDEX CONCURRENTLY users_age_idx ON users (age); ALTER TABLE users ADD COLUMN city text'],
    'index last' => ['ALTER TABLE users ADD COLUMN age int; CREATE INDEX CONCURRENTLY users_age_idx ON users (age)'],
]);

test('two non transactional statements in one migration are refused', function () {
    $result = inspectMigration('CREATE INDEX CONCURRENTLY a_idx ON a (x); CREATE INDEX CONCURRENTLY b_idx ON b (x)');

    expect($result->passes())->toBeFalse()
        ->and(implode("\n", $result->violations))->toContain('Statement 1:')
        ->and(implode("\n", $result->violations))->toContain('Statement 2:');
});

test('statements that only look like non transactional ones stay transactional', function (string $sql) {
    $result = inspectMigration($sql);

    expect($result->passes())->toBeTrue()
        ->and($result->txMode)->toBe(MigrationTxMode::Transactional);
})->with([
    'plain index' => ['CREATE INDEX users_age_idx ON users (age)'],
    'quoted table named concurrently' => ['CREATE INDEX i ON "concurrently" (a)'],
    'string literal' => ["COMMENT ON TABLE users IS 'CREATE INDEX CONCURRENTLY'"],
    'cluster with table' => ['CLUSTER users USING users_pkey'],
    'reindex table' => ['REINDEX TABLE users'],
    'detach without concurrently' => ['ALTER TABLE events DETACH PARTITION events_old'],
    'create table' => ['CREATE TABLE database_t (id int)'],
    'discard plans' => ['DISCARD PLANS'],
]);

test('concurrently is not special on mysql', function () {
    $result = inspectMigration('ALTER TABLE users ADD COLUMN age int; ALTER TABLE users ADD COLUMN city text', DbDriver::Mariadb);

    expect($result->txMode)->toBe(MigrationTxMode::PerStatement);
});

test('SQL Server and SQLite migrations are refused', function (DbDriver $driver) {
    $result = inspectMigration('CREATE TABLE t (id int)', $driver);

    expect($result->passes())->toBeFalse()
        ->and($result->txMode)->toBeNull()
        ->and($result->statements)->toBe([])
        ->and($result->violations[0])->toContain('not supported');
})->with([DbDriver::Sqlsrv, DbDriver::Sqlite]);

test('an empty migration is refused', function () {
    expect(inspectMigration('  ')->passes())->toBeFalse()
        ->and(inspectMigration('-- nothing')->passes())->toBeFalse();
});

test('transaction control behind a version comment is refused', function () {
    $result = inspectMigration('ALTER TABLE t ADD COLUMN a int; /*!50000 COMMIT */ SELECT 1', DbDriver::Mysql);

    expect($result->passes())->toBeFalse()
        ->and(implode("\n", $result->violations))->toContain('not allowed in a migration');
});

test('a version comment that stands alone as a statement does not enter the statement list', function () {
    // The executor sends preparedStatements(), never the raw script, so what
    // is inspected is what runs: the lone executable comment is not run.
    $result = inspectMigration('ALTER TABLE t ADD COLUMN a int; /*!40101 COMMIT */', DbDriver::Mysql);

    expect($result->passes())->toBeTrue()
        ->and($result->preparedStatements())->toBe(['ALTER TABLE t ADD COLUMN a int']);
});

test('migration violations map onto the existing guard rule labels', function () {
    $transaction = inspectMigration('BEGIN; CREATE TABLE t (id int); COMMIT');
    $mixed = inspectMigration('VACUUM t; CREATE TABLE u (id int)');

    expect(GuardRule::fromViolations($transaction->violations))->toContain(GuardRule::TransactionControl)
        ->and(GuardRule::fromViolations($mixed->violations))->toContain(GuardRule::TransactionControl);
});

test('inspect() keeps its transaction behaviour after a migration inspection', function () {
    $inspector = app(SqlInspector::class);
    $inspector->inspectMigration('ALTER TABLE t ADD COLUMN a int; ALTER TABLE t ADD COLUMN b int', DbDriver::Pgsql);

    $request = $inspector->inspect('BEGIN; UPDATE t SET a = 1 WHERE id = 1; COMMIT', DbDriver::Pgsql);

    expect($request->passes())->toBeTrue()
        ->and($request->isTransaction)->toBeTrue();
});
