<?php

/*
 * A "?" in a migration (ADR-031). PostgreSQL has operators spelled with it
 * (jsonb ?, ?|, ?&) and PDO reads each as a parameter behind a server-side
 * prepare, so the executor sends such a statement as written. That must not let
 * one message carry a second command the guard did not see, whatever an earlier
 * statement did to the way the session reads text.
 * MySQL and MariaDB keep the prepared path; a "?" in their literals, comments
 * and stored routines runs as before.
 *
 * The guard refuses the scripts the executor is defended against here, so
 * those tests put a guard in front of it that lets them through (see
 * acceptClientEncodingChanges() and readOneStatementPerLine()); the guard's own
 * refusal has tests of its own.
 *
 * Group "integration"; skipped without QUERYPROXY_IT_* or on another driver.
 */

use App\Enums\DbDriver;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTxMode;
use App\Enums\StatementType;
use App\Services\Sql\MigrationInspectionResult;
use App\Services\Sql\SqlInspector;
use App\Services\Sql\StatementInfo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Integration\IntegrationTarget;
use Tests\Integration\Migrations\MigrationItWorld;

beforeEach(function () {
    if (! IntegrationTarget::configured()) {
        IntegrationTarget::failIfRequired('the server is not configured.');
        $this->markTestSkipped(IntegrationTarget::SKIP_MESSAGE);
    }

    $pgsql = IntegrationTarget::driver() === DbDriver::Pgsql && IntegrationTarget::flavor() === '';

    if (! $pgsql && ! IntegrationTarget::isMysqlFamily()) {
        $this->markTestSkipped('PostgreSQL, MySQL and MariaDB only.');
    }

    Notification::fake();

    $this->it = IntegrationTarget::start();
    $this->world = MigrationItWorld::make($this->it);
});

afterEach(function () {
    if (isset($this->it)) {
        $this->it->stop();
    }
});

/** The real guard without its client encoding rule. */
function acceptClientEncodingChanges(): void
{
    app()->instance(SqlInspector::class, new class extends SqlInspector
    {
        public function inspectMigration(string $sql, DbDriver $driver): MigrationInspectionResult
        {
            $result = parent::inspectMigration($sql, $driver);
            $others = array_values(array_filter(
                $result->violations,
                fn (string $violation): bool => ! str_contains($violation, 'QueryProxy reads the SQL as UTF-8'),
            ));

            return new MigrationInspectionResult($result->statements, $others, $others === [] ? MigrationTxMode::Transactional : null);
        }
    });
}

/** A guard that takes each line for one write, as one that misreads the quoting would. */
function readOneStatementPerLine(): void
{
    app()->instance(SqlInspector::class, new class extends SqlInspector
    {
        public function inspectMigration(string $sql, DbDriver $driver): MigrationInspectionResult
        {
            $statements = array_map(function (string $line): StatementInfo {
                $line = rtrim($line, ';');

                return new StatementInfo($line, $line, StatementType::Write, false);
            }, explode("\n", $sql));

            return new MigrationInspectionResult($statements, [], MigrationTxMode::Transactional);
        }
    });
}

const SECOND_COMMAND_SCRIPT = "INSERT INTO {m1} (note) VALUES (\$a\$'\$a\$); GRANT SELECT ON {m1} TO PUBLIC; -- '";

/*
 * Read as UTF-8, the second command of these is text inside a string. The
 * server, reading the same bytes under the changed session, ends the string
 * early. SHIFT_JIS_2004 turns the two bytes after the first one of "Á_" into
 * a "\".
 */
function clientEncodingScripts(): array
{
    return [
        'a hidden INSERT' => [<<<'SQL'
            SET client_encoding = 'SHIFT_JIS_2004';
            INSERT INTO {m1} VALUES (E'Á_\'); INSERT INTO {m1} VALUES ($$second$$); -- ')
            SQL],
        'a hidden INSERT next to a ? operator' => [<<<'SQL'
            SET client_encoding = 'SHIFT_JIS_2004';
            INSERT INTO {m1} VALUES (concat('{}'::jsonb ? 'k', E'Á_\')); INSERT INTO {m1} VALUES ($$second$$); -- '))
            SQL],
        // The COMMIT would end the executor's transaction: the failure after it must still leave nothing.
        'a hidden COMMIT' => [<<<'SQL'
            SET client_encoding = 'SHIFT_JIS_2004';
            INSERT INTO {m1} VALUES (E'Á_\'); COMMIT; -- ');
            INSERT INTO {m9} VALUES (1)
            SQL],
        'a hidden COMMIT next to a ? operator' => [<<<'SQL'
            SET client_encoding = 'SHIFT_JIS_2004';
            INSERT INTO {m1} VALUES (concat('{}'::jsonb ? 'k', E'Á_\')); COMMIT; -- '));
            INSERT INTO {m9} VALUES (1)
            SQL],
        'no backslash in the script' => [<<<'SQL'
            SET backslash_quote = on;
            SET client_encoding = 'SHIFT_JIS_2004';
            INSERT INTO {m1} SELECT concat(E'Á_', ' ); INSERT INTO {m1} VALUES ($$second$$); -- ')
            SQL],
        'no backslash, next to a ? operator' => [<<<'SQL'
            SET backslash_quote = on;
            SET client_encoding = 'SHIFT_JIS_2004';
            INSERT INTO {m1} SELECT concat('{}'::jsonb ? 'k', E'Á_', ' ); INSERT INTO {m1} VALUES ($$second$$); -- ')
            SQL],
        'the encoding set through set_config()' => [<<<'SQL'
            SELECT set_config('client_encoding', 'SHIFT_JIS_2004', true);
            INSERT INTO {m1} VALUES (concat('{}'::jsonb ? 'k', E'Á_\')); INSERT INTO {m1} VALUES ($$second$$); -- '))
            SQL],
    ];
}

test('PostgreSQL: the jsonb ? operators run and the affected rows are recorded', function () {
    if (IntegrationTarget::driver() !== DbDriver::Pgsql) {
        $this->markTestSkipped('PostgreSQL only.');
    }

    $w = $this->world;

    $w->publish(<<<'SQL'
        CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY, data JSONB NOT NULL, note TEXT);
        INSERT INTO {m1} (id, data) VALUES (1, '{"key": 1}'), (2, '{"other": 1}'), (3, '{"key": 2}');
        -- which rows have the key?
        UPDATE {m1} SET note = 'has it?' WHERE data ? 'key';
        UPDATE {m1} SET note = 'either' WHERE data ?| array['other', 'none'] AND data ?& array['other'];
        UPDATE {m1} SET note = note WHERE data ? 'key' RETURNING id;
        SELECT id FROM {m1} WHERE data ? 'key'
        SQL);

    $run = $w->apply();
    $step = $w->step($run, 1);

    expect($step->error_message)->toBeNull()
        ->and($run->status)->toBe(MigrationRunStatus::Succeeded)
        ->and($step->status)->toBe(MigrationStepStatus::Applied)
        ->and($step->tx_mode)->toBe(MigrationTxMode::Transactional)
        ->and($step->statements->pluck('affected_rows')->all())->toBe([0, 3, 2, 1, 2, 2])
        ->and($step->statements->whereNull('duration_ms'))->toBeEmpty()
        ->and($this->it->admin()->table($this->it->table('m1'))->orderBy('id')->pluck('note')->all())
        ->toBe(['has it?', 'either', 'has it?']);
});

test('PostgreSQL: a ? operator runs next to a ; in comments, strings and function bodies, and outside a transaction', function () {
    if (IntegrationTarget::driver() !== DbDriver::Pgsql) {
        $this->markTestSkipped('PostgreSQL only.');
    }

    $w = $this->world;
    $function = $this->it->table('count_keys');

    $w->publish(<<<SQL
        CREATE TABLE {m1} (data JSONB NOT NULL, note TEXT);
        INSERT INTO {m1} (data, note) VALUES ('{"k": 1}', 'why?; because');
        /* really?; yes */ UPDATE {m1} SET note = 'a; b?' WHERE data ? 'k';
        UPDATE {m1} SET note = E'a;\\tb?' WHERE data ? 'k';
        CREATE FUNCTION {$function}() RETURNS BIGINT LANGUAGE sql AS \$\$ SELECT count(*) FROM {m1} WHERE data ? 'k'; \$\$
        SQL);
    // Runs on its own, outside a transaction block.
    $w->publish("CREATE INDEX CONCURRENTLY {m1}_keyed ON {m1} (note) WHERE data ? 'k'");

    try {
        $run = $w->apply();

        expect($w->step($run, 1)->error_message)->toBeNull()
            ->and($w->step($run, 2)->error_message)->toBeNull()
            ->and($run->status)->toBe(MigrationRunStatus::Succeeded)
            ->and($w->step($run, 2)->tx_mode)->toBe(MigrationTxMode::NonTransactional)
            ->and($w->ledger())->toBe([1, 2])
            ->and($this->it->admin()->table($this->it->table('m1'))->value('note'))->toBe("a;\tb?")
            ->and((int) $this->it->admin()->selectOne("SELECT {$function}() AS n")->n)->toBe(1);
    } finally {
        $this->it->admin()->unprepared("DROP FUNCTION IF EXISTS {$function}()");
    }
});

test('PostgreSQL: a statement the guard did not see is still refused by the server', function () {
    if (IntegrationTarget::driver() !== DbDriver::Pgsql) {
        $this->markTestSkipped('PostgreSQL only.');
    }

    $w = $this->world;
    readOneStatementPerLine();

    $w->publish('CREATE TABLE {m1} (note TEXT)');
    $w->publish(SECOND_COMMAND_SCRIPT);

    $run = $w->apply();
    $step = $w->step($run, 2);
    $granted = $this->it->admin()->selectOne("SELECT has_table_privilege('public', ?, 'SELECT') AS granted", [$this->it->table('m1')]);

    expect($step->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->statements)->not->toBeEmpty()
        ->and($granted->granted)->toBeFalse()
        ->and($this->it->admin()->table($this->it->table('m1'))->count())->toBe(0);
});

test('PostgreSQL: only a statement with a ? operator goes without a server-side prepare', function () {
    if (IntegrationTarget::driver() !== DbDriver::Pgsql) {
        $this->markTestSkipped('PostgreSQL only.');
    }

    $w = $this->world;

    // Each statement counts its own server-side prepared statement, which exists only on the prepared path.
    $count = "count(*) FROM pg_prepared_statements WHERE statement LIKE '%INSERT INTO {m1}%'";
    $w->publish(<<<SQL
        CREATE TABLE {m1} (form TEXT NOT NULL, prepared BIGINT NOT NULL);
        INSERT INTO {m1} SELECT 'operator', {$count} AND '{}'::jsonb ? 'k' IS NOT NULL;
        INSERT INTO {m1} SELECT 'none', {$count};
        INSERT INTO {m1} SELECT 'literal ?', {$count};
        /* comment ? */ INSERT INTO {m1} SELECT 'comment', {$count}
        SQL);

    $run = $w->apply();

    expect($w->step($run, 1)->error_message)->toBeNull()
        ->and($this->it->admin()->table($this->it->table('m1'))->pluck('prepared', 'form')->all())
        ->toEqual(['operator' => 0, 'none' => 1, 'literal ?' => 1, 'comment' => 1]);
});

test('PostgreSQL: no hidden command runs after the session changes how text is read', function (string $script) {
    if (IntegrationTarget::driver() !== DbDriver::Pgsql) {
        $this->markTestSkipped('PostgreSQL only.');
    }

    $w = $this->world;
    // The guard refuses the backslash in that script before any setting rule.
    str_starts_with($script, 'SET standard_conforming_strings') ? readOneStatementPerLine() : acceptClientEncodingChanges();

    $w->publish('CREATE TABLE {m1} (note TEXT)');
    $w->publish($script);

    $run = $w->apply();

    expect($w->step($run, 1)->status)->toBe(MigrationStepStatus::Applied)
        ->and($w->step($run, 2)->status)->toBe(MigrationStepStatus::NotApplied)
        // The executor sent it: the refusal is not the guard's.
        ->and($w->step($run, 2)->statements)->not->toBeEmpty()
        ->and($this->it->admin()->table($this->it->table('m1'))->count())->toBe(0);
})->with([
    ...clientEncodingScripts(),
    'standard_conforming_strings off' => [<<<'SQL'
        SET standard_conforming_strings = off;
        INSERT INTO {m1} VALUES (concat('{}'::jsonb ? 'k', 'a\', ')); INSERT INTO {m1} VALUES ($$second$$); -- '))
        SQL],
]);

/*
 * A superuser target account can replace the functions of pg_catalog, so that
 * one asked about the session answers what the executor wants to hear. The
 * replacement lives in a database of its own, dropped at the end.
 */
test('PostgreSQL: a replaced current_setting() does not vouch for the session', function (string $script) {
    if (IntegrationTarget::driver() !== DbDriver::Pgsql) {
        $this->markTestSkipped('PostgreSQL only.');
    }

    $w = $this->world;
    acceptClientEncodingChanges();
    $database = $this->it->table('replaced');
    $this->it->admin()->unprepared("CREATE DATABASE {$database} TEMPLATE template0 ENCODING 'UTF8'");

    try {
        config(['database.connections.it_admin_replaced' => ['database' => $database] + IntegrationTarget::adminConfig()]);
        $target = $this->it->session('replaced');
        $target->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION pg_catalog.current_setting(text) RETURNS text LANGUAGE sql
            AS $$ SELECT CASE $1 WHEN 'standard_conforming_strings' THEN 'on' ELSE 'UTF8' END $$
            SQL);
        expect($target->selectOne("SELECT pg_catalog.current_setting('application_name') AS answer")->answer)->toBe('UTF8');

        $w->connection->forceFill(['database' => $database])->save();
        $w->publish('CREATE TABLE {m1} (note TEXT)');
        $w->publish($script);

        $run = $w->apply();

        expect($w->step($run, 1)->status)->toBe(MigrationStepStatus::Applied)
            ->and($w->step($run, 2)->status)->toBe(MigrationStepStatus::NotApplied)
            ->and($w->step($run, 2)->statements)->not->toBeEmpty()
            ->and($target->table($this->it->table('m1'))->count())->toBe(0);
    } finally {
        DB::purge('it_admin_replaced');
        // FORCE also ends a session the executor may have left on it.
        $this->it->admin()->unprepared("DROP DATABASE IF EXISTS {$database} WITH (FORCE)");
    }
})->with([
    'a hidden INSERT' => [<<<'SQL'
        SET client_encoding = 'SHIFT_JIS_2004';
        INSERT INTO {m1} VALUES (concat('{}'::jsonb ? 'k', E'Á_\')); INSERT INTO {m1} VALUES ($$second$$); -- '))
        SQL],
    'a hidden COMMIT' => [<<<'SQL'
        SET client_encoding = 'SHIFT_JIS_2004';
        INSERT INTO {m1} VALUES (concat('{}'::jsonb ? 'k', E'Á_\')); COMMIT; -- '));
        INSERT INTO {m9} VALUES (1)
        SQL],
]);

test('PostgreSQL: a statement that changes the encoding itself is still read as it was sent', function () {
    if (IntegrationTarget::driver() !== DbDriver::Pgsql) {
        $this->markTestSkipped('PostgreSQL only.');
    }

    $w = $this->world;
    acceptClientEncodingChanges();

    $w->publish('CREATE TABLE {m1} (note TEXT)');
    // The server converts the whole message before it runs set_config(), so this is one INSERT of one string.
    $w->publish(<<<'SQL'
        INSERT INTO {m1} VALUES (concat(set_config('client_encoding', 'SHIFT_JIS_2004', false), '{}'::jsonb ? 'k', E'Á_\')); INSERT INTO {m1} VALUES ($$second$$); -- '))
        SQL);

    $run = $w->apply();

    expect($w->step($run, 2)->error_message)->toBeNull()
        ->and($w->step($run, 2)->status)->toBe(MigrationStepStatus::Applied)
        ->and($this->it->admin()->table($this->it->table('m1'))->count())->toBe(1);
});

test('PostgreSQL: the guard itself refuses each script that changes the encoding', function (string $script) {
    $result = app(SqlInspector::class)->inspectMigration(strtr($script, ['{m1}' => 'm1', '{m9}' => 'm9']), DbDriver::Pgsql);

    expect($result->passes())->toBeFalse()
        ->and($result->violations)->not->toBeEmpty()
        ->each->toContain('QueryProxy reads the SQL as UTF-8');
})->with([
    ...clientEncodingScripts(),
    'the encoding changed by the statement itself' => [<<<'SQL'
        INSERT INTO {m1} VALUES (concat(set_config('client_encoding', 'SHIFT_JIS_2004', false), 'x'))
        SQL],
]);

test('PostgreSQL: the guard itself refuses to turn standard_conforming_strings off', function () {
    $result = app(SqlInspector::class)->inspectMigration('SET standard_conforming_strings = off', DbDriver::Pgsql);

    expect($result->passes())->toBeFalse()
        ->and($result->violations)->toHaveCount(1)
        ->and($result->violations[0])->toStartWith('Statement 1: SET standard_conforming_strings is not allowed');
});

test('PostgreSQL: the guard itself sees the command behind a dollar-quoted string', function () {
    $result = app(SqlInspector::class)->inspectMigration(strtr(SECOND_COMMAND_SCRIPT, ['{m1}' => 'm1']), DbDriver::Pgsql);

    expect($result->statements)->toHaveCount(2)
        ->and($result->violations)->toBe(['Statement 2: GRANT statements are not allowed through QueryProxy.']);
});

test('MySQL / MariaDB: a ? in a literal or a comment runs and the affected rows are recorded', function () {
    if (! IntegrationTarget::isMysqlFamily()) {
        $this->markTestSkipped('MySQL and MariaDB only.');
    }

    $w = $this->world;

    $w->publish(<<<'SQL'
        CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY, note VARCHAR(50) NOT NULL);
        INSERT INTO {m1} VALUES (1, 'why?'), (2, 'no'), (3, 'no');
        -- really?; yes
        UPDATE {m1} SET note = 'yes?' WHERE note = 'no'
        SQL);

    $run = $w->apply();
    $step = $w->step($run, 1);

    expect($step->error_message)->toBeNull()
        ->and($step->status)->toBe(MigrationStepStatus::Applied)
        ->and($step->statements->pluck('affected_rows')->all())->toBe([0, 3, 2])
        ->and($this->it->admin()->table($this->it->table('m1'))->orderBy('id')->pluck('note')->all())
        ->toBe(['why?', 'yes?', 'yes?']);
});

test('MySQL / MariaDB: triggers, procedures and statements that return rows run as before', function () {
    if (! IntegrationTarget::isMysqlFamily()) {
        $this->markTestSkipped('MySQL and MariaDB only.');
    }

    $w = $this->world;
    $procedure = $this->it->table('touch');

    // Single-statement bodies: the guard splits a BEGIN ... END body at its ";".
    $w->publish(<<<SQL
        CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY, note VARCHAR(50) NOT NULL);
        CREATE TRIGGER {m1}_bi BEFORE INSERT ON {m1} FOR EACH ROW SET NEW.note = CONCAT(NEW.note, '?');
        INSERT INTO {m1} VALUES (1, 'a'), (2, 'b');
        CREATE PROCEDURE {$procedure}() UPDATE {m1} SET note = 'c?' WHERE id = 1;
        CALL {$procedure}();
        SELECT * FROM {m1};
        ANALYZE TABLE {m1};
        UPDATE {m1} SET note = 'd?' WHERE id > 0
        SQL);

    try {
        $run = $w->apply();
        $step = $w->step($run, 1);

        expect($step->error_message)->toBeNull()
            ->and($step->status)->toBe(MigrationStepStatus::Applied)
            ->and($step->statements->pluck('affected_rows')->all())->toBe([0, 0, 2, 0, 1, 2, 1, 2])
            ->and($this->it->admin()->table($this->it->table('m1'))->pluck('note')->all())->toBe(['d?', 'd?']);
    } finally {
        $this->it->admin()->unprepared("DROP PROCEDURE IF EXISTS {$procedure}");
    }
});
