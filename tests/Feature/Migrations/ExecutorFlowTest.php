<?php

use App\Enums\DbDriver;
use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Enums\MigrationTxMode;
use App\Jobs\ApplyMigrationStep;
use App\Models\AuditLog;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\ProjectMigration;
use App\Notifications\MigrationRunFinished;
use App\Notifications\MigrationTargetLocked;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Connections\DynamicConnectionFactory;
use App\Services\Execution\TargetSession;
use App\Services\Migrations\ConnectionMigrationSlot;
use App\Services\Migrations\Contracts\DispatchesMigrationSteps;
use App\Services\Migrations\MigrationChecksum;
use App\Services\Migrations\MigrationExecutor;
use App\Services\Migrations\MigrationRunService;
use App\Services\Migrations\MigrationStateMachine;
use App\Services\Migrations\MigrationStepDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\MigrationRunWorld;

/*
 * The executor's decisions that do not need a target database: claim, slot,
 * the checks before the first statement, how a refusal settles the run, and
 * the dispatcher on the `migrations` queue connection. What happens on a real
 * target (statements, transactions, timeouts) is in tests/Integration/Migrations.
 */

beforeEach(function () {
    Notification::fake();

    // Nothing in these tests may open a session on a target.
    $this->factory = $this->partialMock(DynamicConnectionFactory::class, fn ($mock) => $mock->shouldNotReceive('configure'));
});

/**
 * The world's factory freezes a checksum without the down script it sets afterwards;
 * the executor compares against the real one, so make them agree.
 */
function withHonestChecksums(MigrationRunWorld $world): MigrationRunWorld
{
    foreach ($world->migrations as $migration) {
        $migration->forceFill(['checksum' => MigrationChecksum::ofMigration($migration)])->save();
    }

    return $world;
}

/**
 * An approved run: steps pending, run queued, target claimed by it.
 *
 * @return array{0: MigrationRunWorld, 1: MigrationRun, 2: MigrationStep}
 */
function approvedRun(int $migrations = 1): array
{
    $world = withHonestChecksums(MigrationRunWorld::make($migrations));
    $run = app(MigrationRunService::class)->requestApply($world->target, $world->writer);
    app(MigrationRunApprovalService::class)->approve($run, $world->dba);

    return [$world, $run->refresh(), $run->steps()->first()];
}

test('the dispatcher is bound and queues on the migrations connection without running the step', function () {
    [, , $step] = approvedRun();

    app()->forgetInstance(DispatchesMigrationSteps::class);

    expect(app(DispatchesMigrationSteps::class))->toBeInstanceOf(MigrationStepDispatcher::class);

    app(DispatchesMigrationSteps::class)->dispatchStep($step);

    $row = DB::table('jobs')->sole();

    // QUEUE_CONNECTION is sync in the test environment; the step still only waits in the queue.
    expect($row->queue)->toBe('migrations')
        ->and(json_decode($row->payload, true)['displayName'])->toBe(ApplyMigrationStep::class)
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::Pending);
});

test('the job row of a dispatch belongs to the surrounding transaction', function () {
    [, , $step] = approvedRun();
    app()->forgetInstance(DispatchesMigrationSteps::class);

    try {
        DB::transaction(function () use ($step) {
            app(DispatchesMigrationSteps::class)->dispatchStep($step);

            expect(DB::table('jobs')->count())->toBe(1);

            throw new RuntimeException('undo');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('jobs')->count())->toBe(0);
});

test('the step job is single try, carries the migration timeout and goes to the migrations queue', function () {
    [, , $step] = approvedRun();

    config(['queryproxy.migrations.timeout' => 3600]);

    $job = new ApplyMigrationStep($step);

    expect($job->tries)->toBe(1)
        ->and($job->connection)->toBe('migrations')
        ->and($job->queue)->toBe('migrations')
        ->and($job->timeout)->toBe(3600);

    $step->forceFill(['timeout_seconds' => 120])->save();
    expect((new ApplyMigrationStep($step->fresh()))->timeout)->toBe(120);

    $step->forceFill(['timeout_seconds' => 99999])->save();
    expect((new ApplyMigrationStep($step->fresh()))->timeout)->toBe(3600);
});

test('a job that finds the slot busy queues a fresh copy for later', function () {
    [, , $step] = approvedRun();

    $executor = Mockery::mock(MigrationExecutor::class);
    $executor->shouldReceive('execute')->once()->andReturnFalse();

    (new ApplyMigrationStep($step))->handle($executor);

    $row = DB::table('jobs')->sole();

    expect($row->queue)->toBe('migrations')
        ->and((int) $row->available_at)->toBeGreaterThan(now()->getTimestamp());
});

test('a refused migration ends the run, locks the target and tells the people who must know', function () {
    [$world, $run, $step] = approvedRun();

    // Content changed after publish: the checksum no longer matches.
    ProjectMigration::whereKey($world->migrations[1]->id)->update(['up_sql' => 'DROP TABLE users']);

    expect(app(MigrationExecutor::class)->execute($step, 'worker-a'))->toBeTrue();

    $step->refresh();
    $run->refresh();
    $target = $world->target->fresh();

    expect($step->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->error_message)->toContain('checksum')
        ->and($step->finished_at)->not->toBeNull()
        ->and($run->status)->toBe(MigrationRunStatus::Failed)
        ->and($run->started_at)->not->toBeNull()
        ->and($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->locked_reason)->toBe(MigrationLockReason::Failed)
        ->and($target->locked_step_id)->toBe($step->id)
        ->and($target->active_run_id)->toBeNull()
        ->and(app(ConnectionMigrationSlot::class)->holder($world->connection->id))->toBeNull()
        ->and($step->statements)->toHaveCount(0);

    expect(AuditLog::where('action', 'migration_run.started')->count())->toBe(1)
        ->and(AuditLog::where('action', 'migration_run.step_failed')->sole()->metadata['outcome'])->toBe('not_applied')
        ->and(AuditLog::where('action', 'migration_target.locked')->sole()->metadata['reason'])->toBe('failed');

    Notification::assertSentTo($world->writer, MigrationRunFinished::class);
    Notification::assertSentTo($world->dba, MigrationTargetLocked::class);
});

test('the guard is applied again at run time', function () {
    [$world, , $step] = approvedRun();

    $up = 'COMMIT';
    ProjectMigration::whereKey($world->migrations[1]->id)->update(['up_sql' => $up, 'checksum' => MigrationChecksum::for($up, 'DROP TABLE t1')]);
    $step->forceFill(['checksum' => MigrationChecksum::for($up, 'DROP TABLE t1')])->save();

    app(MigrationExecutor::class)->execute($step->fresh(), 'worker-a');

    expect($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->fresh()->error_message)->toContain('guard');
});

test('a changed transaction classification is refused', function () {
    [, , $step] = approvedRun();

    // Published as transactional on a PostgreSQL target; the step says otherwise.
    $step->forceFill(['tx_mode' => MigrationTxMode::PerStatement])->save();

    app(MigrationExecutor::class)->execute($step->fresh(), 'worker-a');

    expect($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->fresh()->error_message)->toContain('differently');
});

test('only PostgreSQL, MySQL and MariaDB targets are run', function () {
    [$world, , $step] = approvedRun();

    $world->connection->forceFill(['driver' => 'sqlsrv'])->save();

    app(MigrationExecutor::class)->execute($step, 'worker-a');

    expect($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->fresh()->error_message)->toContain('not supported');
});

test('a rollback of a migration that is not in the ledger is refused', function () {
    $world = withHonestChecksums(MigrationRunWorld::make(1));
    $run = $world->pendingRun(kind: MigrationRunKind::Rollback);
    $run->forceFill(['status' => MigrationRunStatus::Queued])->save();
    $step = MigrationStep::factory()->create([
        'run_id' => $run->id,
        'migration_id' => $world->migrations[1]->id,
        'sequence' => 1,
        'checksum' => $world->migrations[1]->checksum,
        'tx_mode' => null,
    ]);

    app(MigrationExecutor::class)->execute($step, 'worker-a');

    expect($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->fresh()->error_message)->toContain('The migration to roll back is not')
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Locked);
});

test('a second delivery of a step that is no longer pending does nothing', function () {
    [$world, $run, $step] = approvedRun();

    // Another worker already claimed it.
    $world->target->forceFill(['state' => MigrationTargetState::Running])->save();
    $step->forceFill(['status' => MigrationStepStatus::Running, 'worker_id' => 'worker-b'])->save();

    expect(app(MigrationExecutor::class)->execute($step, 'worker-a'))->toBeTrue();

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Running)
        ->and($step->fresh()->worker_id)->toBe('worker-b')
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Queued)
        ->and(app(ConnectionMigrationSlot::class)->holder($world->connection->id))->toBeNull()
        ->and(AuditLog::where('action', 'migration_run.started')->count())->toBe(0);
});

test('a step of a run that is no longer queued or running is not picked up', function () {
    [$world, $run, $step] = approvedRun();
    $run->forceFill(['status' => MigrationRunStatus::Failed])->save();

    expect(app(MigrationExecutor::class)->execute($step, 'worker-a'))->toBeTrue()
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::Pending)
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Ready);
});

test('a step waits while another migration holds the connection and runs once it lets go', function () {
    [$world, $run, $step] = approvedRun();
    $slots = app(ConnectionMigrationSlot::class);

    $other = MigrationStep::factory()->status(MigrationStepStatus::Running)->create();
    expect($slots->acquire($world->connection->id, $other->id, 600))->toBeTrue();

    expect(app(MigrationExecutor::class)->execute($step, 'worker-a'))->toBeFalse();

    // Untouched: not claimed, the target not started.
    expect($step->fresh()->status)->toBe(MigrationStepStatus::Pending)
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Queued)
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and($slots->holder($world->connection->id))->toBe($other->id);

    $slots->release($other->id);
    ProjectMigration::whereKey($world->migrations[1]->id)->update(['up_sql' => 'DROP TABLE users']);

    expect(app(MigrationExecutor::class)->execute($step, 'worker-a'))->toBeTrue()
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied);
});

test('the slot is free, its holder\'s own, or lost to a lapsed lease only when the holder is no longer running', function () {
    $slots = app(ConnectionMigrationSlot::class);
    $world = MigrationRunWorld::make(1);
    $connectionId = $world->connection->id;

    $holder = MigrationStep::factory()->status(MigrationStepStatus::Running)->create();
    $other = MigrationStep::factory()->create();

    expect($slots->acquire($connectionId, $holder->id, 600))->toBeTrue()
        // Taking it again is the same step's own right.
        ->and($slots->acquire($connectionId, $holder->id, 600))->toBeTrue()
        ->and($slots->acquire($connectionId, $other->id, 600))->toBeFalse()
        ->and($slots->extend($connectionId, $other->id, 600))->toBeFalse()
        ->and($slots->release($other->id))->toBeFalse()
        ->and($slots->holder($connectionId))->toBe($holder->id);

    // The lease ran out but the holder is still running: its statement may still be executing.
    DB::table('connection_migration_slots')->where('connection_id', $connectionId)->update(['lease_expires_at' => now()->subMinute()]);

    expect($slots->acquire($connectionId, $other->id, 600))->toBeFalse();

    // Once it is no longer running the lapsed lease can be taken over.
    $holder->forceFill(['status' => MigrationStepStatus::Unknown])->save();

    expect($slots->acquire($connectionId, $other->id, 600))->toBeTrue()
        ->and($slots->holder($connectionId))->toBe($other->id)
        ->and($slots->release($other->id))->toBeTrue()
        ->and($slots->holder($connectionId))->toBeNull();
});

test('slots of different connections do not meet', function () {
    $slots = app(ConnectionMigrationSlot::class);
    $a = MigrationRunWorld::make(1);
    $b = MigrationRunWorld::make(1);

    $stepA = MigrationStep::factory()->create();
    $stepB = MigrationStep::factory()->create();

    expect($slots->acquire($a->connection->id, $stepA->id, 60))->toBeTrue()
        ->and($slots->acquire($b->connection->id, $stepB->id, 60))->toBeTrue();
});

test('the migration session limits follow the engine and the transaction mode', function () {
    config(['queryproxy.migrations.lock_timeout' => 4]);
    $session = app(TargetSession::class);

    // In a transaction the settings are SET LOCAL and the statement timeout sits five seconds under the migration's.
    expect($session->migrationLimitStatements(DbDriver::Pgsql, true, 100))->toBe([
        'SET LOCAL statement_timeout = 95000',
        'SET LOCAL lock_timeout = 4000',
        'SET LOCAL idle_in_transaction_session_timeout = 60000',
    ])
        // A statement outside a transaction block cannot use SET LOCAL.
        ->and($session->migrationLimitStatements(DbDriver::Pgsql, false, 100))->toBe([
            'SET statement_timeout = 95000',
            'SET lock_timeout = 4000',
        ])
        // MySQL has no server-side statement limit for DDL; the metadata lock timeout is the new one.
        ->and($session->migrationLimitStatements(DbDriver::Mysql, false, 100))->toBe([
            'SET SESSION lock_wait_timeout = 4',
            'SET SESSION innodb_lock_wait_timeout = 4',
        ])
        ->and($session->migrationLimitStatements(DbDriver::Mariadb, false, 100))->toBe([
            'SET SESSION max_statement_time = 95',
            'SET SESSION lock_wait_timeout = 4',
            'SET SESSION innodb_lock_wait_timeout = 4',
        ])
        // The limits of a query run are not touched.
        ->and($session->limitStatements(DbDriver::Mysql, false))->not->toContain('SET SESSION lock_wait_timeout = 4');
});

test('a copy that loses the claim leaves the slot of the step that runs', function () {
    [$world, $run, $step] = approvedRun();
    $connectionId = $world->connection->id;
    $realSlots = new ConnectionMigrationSlot;

    // Two copies of the same job: this one takes the slot, but the other copy wins the claim in between.
    $this->partialMock(ConnectionMigrationSlot::class, fn ($mock) => $mock->shouldReceive('acquire')->once()->andReturnUsing(
        function (int $connection, int $stepId, int $lease) use ($realSlots, $world, $step): bool {
            $taken = $realSlots->acquire($connection, $stepId, $lease);

            $world->target->forceFill(['state' => MigrationTargetState::Running])->save();
            $step->forceFill(['status' => MigrationStepStatus::Running, 'worker_id' => 'worker-b', 'lease_expires_at' => now()->addMinutes(5)])->save();

            return $taken;
        },
    ));

    expect(app(MigrationExecutor::class)->execute($step, 'worker-a'))->toBeTrue();

    // The step runs under worker-b, and so does its slot: nothing else may start on the connection.
    $slots = new ConnectionMigrationSlot;
    $other = MigrationStep::factory()->create();

    expect($step->fresh()->worker_id)->toBe('worker-b')
        ->and($slots->holder($connectionId))->toBe($step->id)
        ->and($slots->acquire($connectionId, $other->id, 600))->toBeFalse();
});

test('a copy that lost the claim of a step nobody runs frees the slot it took', function () {
    $world = MigrationRunWorld::make(1);
    $slots = app(ConnectionMigrationSlot::class);
    $idle = MigrationStep::factory()->create();
    $running = MigrationStep::factory()->status(MigrationStepStatus::Running)->create();

    $slots->acquire($world->connection->id, $idle->id, 60);

    expect($slots->releaseIfIdle($running->id))->toBeFalse()
        ->and($slots->releaseIfIdle($idle->id))->toBeTrue()
        ->and($slots->holder($world->connection->id))->toBeNull();

    $slots->acquire($world->connection->id, $running->id, 60);

    expect($slots->releaseIfIdle($running->id))->toBeFalse()
        ->and($slots->holder($world->connection->id))->toBe($running->id);
});

test('a step that cannot mark its run as started still ends the run and locks the target', function () {
    [$world, $run, $step] = approvedRun();
    $calls = 0;

    // The first write of the run (queued to running) fails once, as a short application-database outage would.
    $this->partialMock(MigrationStateMachine::class, fn ($mock) => $mock->shouldReceive('transitionRun')->andReturnUsing(
        function (...$arguments) use (&$calls) {
            if ($calls++ === 0) {
                throw new RuntimeException('application database unavailable');
            }

            return (new MigrationStateMachine)->transitionRun(...$arguments);
        },
    ));

    app(MigrationExecutor::class)->execute($step, 'worker-a');

    expect($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Failed)
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Locked);
});
