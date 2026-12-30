<?php

use App\Enums\DbDriver;
use App\Enums\MigrationStepStatus;
use App\Livewire\Audit\Index as AuditIndex;
use App\Livewire\Migrations\RunShow;
use App\Livewire\Migrations\TargetResolve;
use App\Models\AuditLog;
use App\Models\MaskingRule;
use App\Models\Team;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Connections\DynamicConnectionFactory;
use App\Services\Execution\BackendCanceller;
use App\Services\Execution\TargetSession;
use App\Services\Migrations\MigrationChecksum;
use App\Services\Migrations\MigrationExecutor;
use App\Services\Migrations\MigrationRunService;
use App\Services\Sql\SqlInspector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Support\ApiWorld;
use Tests\Support\FailingTargetConnection;
use Tests\Support\MigrationRunWorld;

/*
 * A failed migration's error message is read by people who see its script only
 * literal-redacted (PRD 2.3, 3.11), so it must not repeat the script. The
 * driver messages below are the ones PostgreSQL, MySQL and MariaDB send;
 * tests/Integration/Migrations/ErrorMessageTest.php gets them from real servers.
 */

const MIGRATION_SECRET = 'orchid-lantern';

beforeEach(function () {
    config(['queryproxy.migrations.enabled' => true]);
    Notification::fake();
});

/** A run of one migration that carries the secret as a literal, refused by the target with the message. */
function failedMigrationRun(DbDriver $driver, string $driverMessage, string $column = 'label', string $value = MIGRATION_SECRET): array
{
    $world = MigrationRunWorld::make(1);
    session(['current_team_id' => $world->team->id]);
    // Names that are not words of the messages: the connection's own are redacted out of them.
    $world->connection->forceFill(['driver' => $driver, 'database' => 'ledger_db', 'username' => 'ledger_login'])->save();

    $sql = "INSERT INTO widgets (id, {$column}) VALUES (1, '{$value}')";
    $migration = $world->migrations[1];
    $migration->forceFill(['up_sql' => $sql, 'down_sql' => null, 'tx_mode' => app(SqlInspector::class)->inspectMigration($sql, $driver)->txMode])->save();
    $migration->forceFill(['checksum' => MigrationChecksum::ofMigration($migration)])->save();

    $run = app(MigrationRunService::class)->requestApply($world->target->fresh(), $world->writer);
    app(MigrationRunApprovalService::class)->approve($run, $world->dba);

    DB::extend('failing_target', fn () => new FailingTargetConnection($driverMessage));
    config(['database.connections.failing_target' => ['driver' => 'failing_target', 'database' => ':memory:']]);
    test()->partialMock(DynamicConnectionFactory::class, fn ($mock) => $mock->shouldReceive('configure')->andReturn('failing_target'));
    test()->partialMock(TargetSession::class, function ($mock) {
        $mock->shouldReceive('enableClientConnectionCheck')->andReturnTrue();
        $mock->shouldReceive('assertMigrationSessionSafe', 'applyMigrationLimits');
    });
    test()->partialMock(BackendCanceller::class, fn ($mock) => $mock->shouldReceive('identify')->andReturnNull());

    app(MigrationExecutor::class)->execute($run->steps()->first(), 'worker');

    return [$world, $run->refresh()];
}

dataset('driver errors that repeat the statement', [
    'PostgreSQL: the line of the statement' => [
        DbDriver::Pgsql,
        "SQLSTATE[42P01]: Undefined table: 7 ERROR:  relation \"widgets\" does not exist\nLINE 1: INSERT INTO widgets (id, label) VALUES (1, 'orchid-lantern')\n                    ^",
        'SQLSTATE[42P01]: Undefined table: 7 ERROR:  relation "widgets" does not exist',
    ],
    'PostgreSQL: the context of a DO block' => [
        DbDriver::Pgsql,
        "SQLSTATE[22012]: Division by zero: 7 ERROR:  division by zero\nCONTEXT:  SQL statement \"INSERT INTO widgets (id, label) VALUES (1/0, 'orchid-lantern')\"\nPL/pgSQL function inline_code_block line 1 at SQL statement",
        "SQLSTATE[22012]: Division by zero: 7 ERROR:  division by zero\nCONTEXT:  PL/pgSQL function inline_code_block line 1 at SQL statement",
    ],
    'MySQL: syntax error' => [
        DbDriver::Mysql,
        "SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near ''orchid-lantern')' at line 1",
        'SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near ? at line 1',
    ],
    'MariaDB: unknown table' => [
        DbDriver::Mariadb,
        "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'app.widgets' doesn't exist",
        "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'app.widgets' doesn't exist",
    ],
]);

test('the message is stored and audited without the text or the values of the script', function (DbDriver $driver, string $driverMessage, string $stored) {
    [, $run] = failedMigrationRun($driver, $driverMessage);

    $step = $run->steps()->first();

    expect($step->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->error_message)->toBe($stored)
        ->and($step->statements()->first()->error_message)->toBe($stored)
        ->and(AuditLog::where('action', 'migration_run.step_failed')->sole()->metadata['error'])->toBe($stored)
        ->and(AuditLog::all()->toJson())->not->toContain(MIGRATION_SECRET);
})->with('driver errors that repeat the statement');

test('a column rule masks the value the server names, though only the script names the column', function (DbDriver $driver, string $driverMessage, string $stored, string $column) {
    // The team has the default rules (`*token*` among them); `salary` is one it wrote itself.
    Team::created(fn (Team $team) => MaskingRule::create([
        'team_id' => $team->id, 'name' => 'Salaries', 'match_type' => 'column', 'pattern' => 'salary', 'strategy' => 'full',
    ]));

    [, $run] = failedMigrationRun($driver, $driverMessage, $column, 'AB-7731');

    expect($run->steps()->first()->error_message)->toBe($stored)
        ->and(AuditLog::where('action', 'migration_run.step_failed')->sole()->metadata['error'])->toBe($stored);
})->with([
    'PostgreSQL: invalid value' => [
        DbDriver::Pgsql,
        'SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type integer: "AB-7731"',
        'SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type integer: "*****"',
    ],
    'MySQL: duplicate entry' => [
        DbDriver::Mysql,
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'AB-7731' for key 'widgets.uq_1'",
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '*****' for key 'widgets.uq_1'",
    ],
])->with(['account_token', 'salary']);

test('no role reads the literal from a page, the API or the audit export', function (string $role) {
    [$world, $run] = failedMigrationRun(DbDriver::Pgsql, "SQLSTATE[42P01]: Undefined table: 7 ERROR:  relation \"widgets\" does not exist\nLINE 1: INSERT INTO widgets (id, label) VALUES (1, 'orchid-lantern')\n                    ^");
    $user = $world->{$role};

    Livewire::actingAs($user)->test(RunShow::class, ['run' => $run])
        ->assertSee('widgets')
        ->assertDontSee(MIGRATION_SECRET);

    if (in_array($role, ['auditor', 'admin'], true)) {
        expect($this->actingAs($user)->get(route('audit.export'))->assertOk()->streamedContent())
            ->toContain('widgets')
            ->not->toContain(MIGRATION_SECRET);
    }

    if (in_array($role, ['dba', 'admin'], true)) {
        Livewire::actingAs($user)->test(TargetResolve::class, ['project' => $world->project, 'target' => $world->target])
            ->assertSee('widgets');
    }

    if ($role === 'auditor') {
        Livewire::actingAs($user)->test(AuditIndex::class)->assertDontSee(MIGRATION_SECRET);
    }

    // The API last: a token call leaves its own guard as the default one.
    $token = ApiWorld::token($user);
    $runResponse = ApiWorld::as($token)->getJson('/api/v1/migration-runs/'.$run->id)->assertOk();
    $targetResponse = ApiWorld::as($token)->getJson('/api/v1/migration-projects/'.$world->project->id.'/targets/'.$world->connection->id)->assertOk();

    foreach ([$runResponse->json('data.steps.0.error_message'), $targetResponse->json('data.locked_step.error_message')] as $message) {
        expect($message)->toContain('widgets')->not->toContain(MIGRATION_SECRET);
    }

    // The auditor gets the script itself only redacted, so nothing else in the answers may carry the literal either.
    if ($role === 'auditor') {
        expect($runResponse->getContent().$targetResponse->getContent())->not->toContain(MIGRATION_SECRET);
    }
})->with(['dba', 'writer', 'reader', 'auditor', 'admin']);
