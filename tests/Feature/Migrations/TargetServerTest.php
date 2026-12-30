<?php

use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Models\AuditLog;
use App\Models\Connection;
use App\Models\MigrationProject;
use App\Models\MigrationTarget;
use App\Notifications\MigrationRunFinished;
use App\Notifications\MigrationTargetLocked;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Connections\DynamicConnectionFactory;
use App\Services\Migrations\MigrationChecksum;
use App\Services\Migrations\MigrationEngineProbe;
use App\Services\Migrations\MigrationExecutor;
use App\Services\Migrations\MigrationProjectService;
use App\Services\Migrations\MigrationRunService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Support\MigrationLocks;
use Tests\Support\MigrationRunWorld;

/*
 * CockroachDB and YugabyteDB are reached through the pgsql driver and are not
 * migration targets (ADR-031, K-8): refused when the target is added, and again
 * before a run, without locking the target. The same on real servers is in
 * tests/Integration/Migrations/TargetServerTest.php.
 */

const COCKROACH_VERSION = 'CockroachDB CCL v25.4.19 (x86_64-pc-linux-gnu, built 2026/10/02, go1.25)';
const YUGABYTE_VERSION = 'PostgreSQL 15.12-YB-2025.2.2.0-b0 on x86_64-pc-linux-gnu, compiled by clang, 64-bit';

/** The probe answers this; nothing connects anywhere. */
function serverAnswers(string $version): void
{
    test()->partialMock(MigrationEngineProbe::class, fn ($mock) => $mock->shouldReceive('version')->andReturn($version));
}

test('the server is told apart by what version() says', function (string $version, bool $unsupported) {
    expect(MigrationEngineProbe::isUnsupportedPgsql($version))->toBe($unsupported);
})->with([
    'PostgreSQL' => ['PostgreSQL 17.6 (Debian 17.6-1.pgdg13+1) on x86_64-pc-linux-gnu', false],
    'CockroachDB' => [COCKROACH_VERSION, true],
    'YugabyteDB' => [YUGABYTE_VERSION, true],
    'YugabyteDB by name' => ['PostgreSQL 11.2 (YugabyteDB 2.20)', true],
]);

test('a CockroachDB or YugabyteDB server does not become a target', function (string $version) {
    serverAnswers($version);
    $world = MigrationRunWorld::make();
    $project = MigrationProject::factory()->create(['team_id' => $world->team->id]);

    expect(fn () => app(MigrationProjectService::class)->addTarget($project, $world->connection, $world->dba))
        ->toThrow(ValidationException::class, 'CockroachDB and YugabyteDB targets are not supported for migrations.')
        ->and($project->targets()->count())->toBe(0)
        ->and(AuditLog::where('action', 'migration_target.added')->count())->toBe(0);
})->with([COCKROACH_VERSION, YUGABYTE_VERSION]);

test('a server that cannot be reached does not become a target, and the message names neither it nor the login', function () {
    $world = MigrationRunWorld::make();
    $project = MigrationProject::factory()->create(['team_id' => $world->team->id]);
    $connection = Connection::factory()->create([
        'team_id' => $world->team->id,
        'host' => '127.0.0.1',
        'port' => '1',
        'database' => 'billing-db',
        'username' => 'billing-login',
        'password' => 'billing-password',
    ]);

    try {
        app(MigrationProjectService::class)->addTarget($project, $connection, $world->dba);
        $this->fail('The target was added.');
    } catch (ValidationException $e) {
        $message = $e->errors()['connection'][0];
    }

    expect($message)->toContain('The target was not added', 'the server could not be reached')
        ->and($message)->not->toContain('127.0.0.1', 'billing', 'SQLSTATE', 'port')
        ->and($project->targets()->count())->toBe(0)
        // The probe's session is not left behind.
        ->and(array_keys(DB::getConnections()))->not->toContain('queryproxy_target_'.$connection->id.'_control');
});

test('a server that answers with a refusal is not reported as a network fault alone', function (string $answer, string $reason) {
    $this->partialMock(MigrationEngineProbe::class)->shouldReceive('version')->andThrow(new PDOException("SQLSTATE[08006] [7] connection to server at \"db.internal\" (10.0.0.5), port 5432 failed: FATAL:  {$answer}"));
    $world = MigrationRunWorld::make();
    $project = MigrationProject::factory()->create(['team_id' => $world->team->id]);

    try {
        app(MigrationProjectService::class)->addTarget($project, $world->connection, $world->dba);
        $this->fail('The target was added.');
    } catch (ValidationException $e) {
        $message = $e->errors()['connection'][0];
    }

    expect($message)->toContain("and {$reason}. Test the connection")
        ->and($message)->not->toContain('db.internal', '10.0.0.5');
})->with([
    'not in pg_hba.conf, older wording' => ['no pg_hba.conf entry for host "10.0.0.9", user "reader", database "app", SSL off', 'the server refused the connection'],
    'too many clients' => ['sorry, too many clients already', 'the server could not be reached or refused the connection'],
    'no CONNECT privilege' => ['permission denied for database "app"', 'the server could not be reached or refused the connection'],
]);

test('a host this instance does not allow is not asked and not added', function () {
    config(['queryproxy.connection_host_denylist' => ['db.internal']]);
    $world = MigrationRunWorld::make();
    $project = MigrationProject::factory()->create(['team_id' => $world->team->id]);

    expect(fn () => app(MigrationProjectService::class)->addTarget($project, $world->connection, $world->dba))
        ->toThrow(ValidationException::class, 'this instance does not allow connections to it')
        ->and(MigrationTarget::where('project_id', $project->id)->count())->toBe(0);
});

test('the server is asked before the transaction that adds the target', function () {
    $world = MigrationRunWorld::make();
    $project = MigrationProject::factory()->create(['team_id' => $world->team->id]);
    $outside = DB::transactionLevel();
    $asked = null;

    $this->partialMock(MigrationEngineProbe::class)->shouldReceive('version')->andReturnUsing(function () use (&$asked) {
        $asked = DB::transactionLevel();

        return 'PostgreSQL 17.6';
    });

    app(MigrationProjectService::class)->addTarget($project, $world->connection, $world->dba);

    expect($asked)->toBe($outside)
        ->and($project->targets()->count())->toBe(1);
});

/**
 * The target session of the executor, answered by a SQLite database that knows
 * version() and current_setting() and reports the given server.
 */
function sessionAnswers(string $version): void
{
    config(['database.connections.fake_target' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    DB::purge('fake_target');

    $pdo = DB::connection('fake_target')->getPdo();
    $pdo->sqliteCreateFunction('version', fn (): string => $version);
    $pdo->sqliteCreateFunction('current_setting', fn (): string => '150000');

    test()->partialMock(DynamicConnectionFactory::class, fn ($mock) => $mock->shouldReceive('configure')->andReturn('fake_target'));
}

test('a connection that points at such a server at run time fails the run and leaves the target ready', function (string $version) {
    Notification::fake();
    $world = MigrationRunWorld::make(2);

    foreach ($world->migrations as $migration) {
        $migration->forceFill(['checksum' => MigrationChecksum::ofMigration($migration)])->save();
    }

    $run = app(MigrationRunService::class)->requestApply($world->target, $world->writer);
    app(MigrationRunApprovalService::class)->approve($run, $world->dba);
    sessionAnswers($version);

    expect(app(MigrationExecutor::class)->execute($run->steps()->first(), 'worker'))->toBeTrue();

    $step = $run->steps()->first();
    $target = $world->target->fresh();

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Failed)
        ->and($step->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->error_message)->toBe('CockroachDB and YugabyteDB targets are not supported for migrations.')
        ->and($step->statements()->count())->toBe(0)
        ->and($target->state)->toBe(MigrationTargetState::Ready)
        ->and($target->active_run_id)->toBeNull()
        ->and($target->locked_step_id)->toBeNull()
        ->and(DB::table('connection_migration_slots')->where('step_id', $step->id)->count())->toBe(0)
        ->and(AuditLog::where('action', 'migration_run.step_failed')->count())->toBe(1)
        ->and(AuditLog::where('action', 'migration_target.locked')->count())->toBe(0);

    Notification::assertSentTo($world->writer, MigrationRunFinished::class);
    Notification::assertNotSentTo([$world->writer, $world->dba], MigrationTargetLocked::class);
})->with([COCKROACH_VERSION, YUGABYTE_VERSION]);

test('a retry run refused that way leaves the target as locked as it found it', function () {
    Notification::fake();
    $world = MigrationRunWorld::make(1);
    $world->migrations[1]->forceFill(['checksum' => MigrationChecksum::ofMigration($world->migrations[1])])->save();
    MigrationLocks::lock($world, MigrationStepStatus::NotApplied, toSequence: 1);

    $run = app(MigrationRunService::class)->requestRetry($world->target, $world->dba);
    app(MigrationRunApprovalService::class)->approve($run, $world->otherDba);
    $run->steps()->update(['checksum' => $world->migrations[1]->checksum]);
    sessionAnswers(COCKROACH_VERSION);

    app(MigrationExecutor::class)->execute($run->steps()->first(), 'worker');

    $target = $world->target->fresh();

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Failed)
        ->and($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->locked_step_id)->toBe($run->steps()->first()->id)
        ->and($target->active_run_id)->toBeNull();
});
