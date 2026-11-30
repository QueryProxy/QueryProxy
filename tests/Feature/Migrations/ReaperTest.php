<?php

use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Enums\MigrationTxMode;
use App\Jobs\ApplyMigrationStep;
use App\Models\AuditLog;
use App\Models\MigrationRun;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use App\Notifications\MigrationRunFinished;
use App\Notifications\MigrationTargetLocked;
use App\Services\Execution\BackendCanceller;
use App\Services\Migrations\ConnectionMigrationSlot;
use App\Services\Migrations\InvalidMigrationTransition;
use App\Services\Migrations\MigrationLedger;
use App\Services\Migrations\MigrationReaper;
use App\Services\Migrations\MigrationStateMachine;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Notification;
use Tests\Support\MigrationRunWorld;

/*
 * The reaper's decisions (R1-R4, ADR-031) with the target replaced by a mock of
 * BackendCanceller: which step counts as orphaned, what each state of the
 * target makes of it, and what the settlement writes (step, statements, run,
 * target, slot, audit, notifications). The same decisions against a real
 * PostgreSQL and MySQL are in tests/Integration/Migrations/Reaper*Test.php.
 */

beforeEach(function () {
    Notification::fake();
    config(['queryproxy.migrations.enabled' => true]);

    $this->canceller = Mockery::mock(BackendCanceller::class);
    $this->instance(BackendCanceller::class, $this->canceller);
});

/**
 * A run that is running on its target with one step the worker left behind:
 * lease out and heartbeat an hour old, unless $step says otherwise.
 *
 * @param  array<string, mixed>  $step
 * @return array{0: MigrationRunWorld, 1: MigrationRun, 2: MigrationStep}
 */
function orphanedStep(array $step = [], string $driver = 'pgsql', MigrationTxMode $mode = MigrationTxMode::Transactional): array
{
    $world = MigrationRunWorld::make(2);
    $world->connection->forceFill(['driver' => $driver])->save();

    $run = $world->pendingRun(from: 1, to: 2);
    $run->forceFill(['status' => MigrationRunStatus::Running, 'started_at' => now()->subHour()])->save();
    $world->target->forceFill(['state' => MigrationTargetState::Running])->save();

    $step = MigrationStep::factory()->create($step + [
        'run_id' => $run->id,
        'migration_id' => $world->migrations[1]->id,
        'sequence' => 1,
        'tx_mode' => $mode,
        'status' => MigrationStepStatus::Running,
        'worker_id' => 'dead-worker',
        'started_at' => now()->subHour(),
        'heartbeat_at' => now()->subHour(),
        'lease_expires_at' => now()->subMinute(),
        'backend_pid' => 4242,
        'backend_session' => '2026-11-30 10:00:00+00',
    ]);

    // The second migration waits behind it.
    MigrationStep::factory()->create([
        'run_id' => $run->id,
        'migration_id' => $world->migrations[2]->id,
        'sequence' => 2,
        'tx_mode' => $mode,
    ]);

    app(ConnectionMigrationSlot::class)->acquire($world->connection->id, $step->id, 600);

    return [$world, $run->refresh(), $step->refresh()];
}

function statementOf(MigrationStep $step, int $ordinal, MigrationStatementStatus $status): MigrationStatementExecution
{
    $statement = new MigrationStatementExecution;
    $statement->forceFill(['step_id' => $step->id, 'ordinal' => $ordinal, 'status' => $status, 'started_at' => now()->subHour()])->save();

    return $statement;
}

function reap(): array
{
    return app(MigrationReaper::class)->reap();
}

test('the reaper does nothing to a step whose worker is alive', function () {
    [, , $step] = orphanedStep(['heartbeat_at' => now()->subSeconds(10), 'lease_expires_at' => now()->addMinutes(10)]);

    expect(reap())->toBe(['settled' => 0, 'deferred' => 0, 'redispatched' => 0])
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::Running);
});

test('a silent heartbeat alone is not enough while the session is still on the target', function () {
    [, , $step] = orphanedStep(['heartbeat_at' => now()->subMinutes(5), 'lease_expires_at' => now()->addMinutes(10)]);

    $this->canceller->shouldReceive('sessionExists')->once()->andReturnTrue();

    expect(reap()['settled'])->toBe(0)
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::Running)
        // Not fenced either: the worker may still write.
        ->and($step->fresh()->lease_expires_at->isFuture())->toBeTrue();
});

test('R1: no session on the target and a silent heartbeat settle the step before its lease is out', function () {
    [$world, $run, $step] = orphanedStep(
        ['heartbeat_at' => now()->subMinutes(5), 'lease_expires_at' => now()->addMinutes(10), 'pg_xid' => '777'],
    );

    // First look for R1, second in stopSession().
    $this->canceller->shouldReceive('sessionExists')->twice()->andReturnFalse();
    $this->canceller->shouldReceive('transactionStatus')->once()->with(Mockery::any(), '777')->andReturn(BackendCanceller::XACT_ABORTED);

    expect(reap()['settled'])->toBe(1)
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Failed);
});

test('R1 needs a recorded session: without one only the lease can orphan a step', function () {
    [, , $step] = orphanedStep(['heartbeat_at' => now()->subMinutes(5), 'lease_expires_at' => now()->addMinutes(10), 'backend_pid' => null]);

    $this->canceller->shouldNotReceive('sessionExists');

    expect(reap()['settled'])->toBe(0)
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::Running);
});

test('a transaction that committed is written as applied with its proof, and the target stays locked', function () {
    [$world, $run, $step] = orphanedStep(['status' => MigrationStepStatus::Committing, 'pg_xid' => '4711']);
    statementOf($step, 1, MigrationStatementStatus::Succeeded);

    $this->canceller->shouldReceive('sessionExists')->andReturnFalse();
    $this->canceller->shouldReceive('transactionStatus')->once()->with(Mockery::any(), '4711')->andReturn(BackendCanceller::XACT_COMMITTED);

    expect(reap()['settled'])->toBe(1);

    $step->refresh();
    $target = $world->target->fresh();

    expect($step->status)->toBe(MigrationStepStatus::Applied)
        ->and($step->finished_at)->not->toBeNull()
        ->and($step->error_message)->toBeNull()
        ->and($step->statements->first()->status)->toBe(MigrationStatementStatus::Succeeded)
        // In the ledger, so the next migration is the pending one, and yet nothing else runs.
        ->and(app(MigrationLedger::class)->applied($target)->pluck('sequence')->all())->toBe([1])
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Failed)
        ->and($run->fresh()->finished_at)->not->toBeNull()
        ->and($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->locked_reason)->toBe(MigrationLockReason::Interrupted)
        ->and($target->locked_step_id)->toBe($step->id)
        ->and($target->active_run_id)->toBeNull()
        ->and(app(ConnectionMigrationSlot::class)->holder($world->connection->id))->toBeNull();

    $verified = AuditLog::where('action', 'migration_run.step_verified')->sole();

    expect($verified->metadata)->toMatchArray(['step_id' => $step->id, 'proof' => 'pg_xact_status', 'xid' => '4711', 'settled_by' => 'reaper', 'actor' => 'system'])
        ->and($verified->user_id)->toBeNull()
        ->and(AuditLog::where('action', 'migration_target.locked')->sole()->metadata['reason'])->toBe('interrupted')
        ->and(AuditLog::where('action', 'migration_run.step_failed')->count())->toBe(0);

    Notification::assertSentTo($world->dba, MigrationTargetLocked::class);
    Notification::assertSentTo($world->writer, MigrationRunFinished::class);
});

test('a transaction the target rolled back is not applied and its statements are rolled back', function () {
    [$world, , $step] = orphanedStep(['pg_xid' => '4712']);
    statementOf($step, 1, MigrationStatementStatus::Succeeded);
    statementOf($step, 2, MigrationStatementStatus::Started);

    $this->canceller->shouldReceive('sessionExists')->andReturnFalse();
    $this->canceller->shouldReceive('transactionStatus')->once()->andReturn(BackendCanceller::XACT_ABORTED);

    reap();

    $step->refresh();

    expect($step->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->error_message)->toContain('rolled it back')
        ->and($step->statements->pluck('status.value')->all())->toBe(['rolled_back', 'rolled_back'])
        ->and(app(MigrationLedger::class)->applied($world->target))->toHaveCount(0)
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Locked)
        ->and($world->target->fresh()->locked_reason)->toBe(MigrationLockReason::Interrupted);

    $failed = AuditLog::where('action', 'migration_run.step_failed')->sole()->metadata;

    expect($failed['outcome'])->toBe('not_applied')
        ->and($failed['proof'])->toBe('pg_xact_status');
});

test('a transaction without a recorded xid never sent a statement and is not applied', function () {
    [$world, , $step] = orphanedStep(['pg_xid' => null]);

    $this->canceller->shouldReceive('sessionExists')->andReturnFalse();
    $this->canceller->shouldNotReceive('transactionStatus');

    reap();

    expect($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->fresh()->error_message)->toContain('nothing was run')
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Locked);
});

test('a transaction the server no longer knows is unknown', function () {
    [$world, , $step] = orphanedStep(['pg_xid' => '4713']);
    statementOf($step, 1, MigrationStatementStatus::Started);

    $this->canceller->shouldReceive('sessionExists')->andReturnFalse();
    $this->canceller->shouldReceive('transactionStatus')->once()->andReturn(BackendCanceller::XACT_UNKNOWN);

    reap();

    $target = $world->target->fresh();

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Unknown)
        ->and($step->fresh()->statements->first()->status)->toBe(MigrationStatementStatus::Unknown)
        ->and($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->locked_reason)->toBe(MigrationLockReason::Unknown)
        ->and(AuditLog::where('action', 'migration_run.step_unknown')->sole()->metadata['session'])->toBe('gone');
});

test('a transaction still in progress, or a target that cannot be asked, is looked at again later', function (?string $answer) {
    [$world, $run, $step] = orphanedStep(['pg_xid' => '4714']);

    $this->canceller->shouldReceive('sessionExists')->andReturnFalse();
    $this->canceller->shouldReceive('transactionStatus')->once()->andReturn($answer);

    expect(reap())->toBe(['settled' => 0, 'deferred' => 1, 'redispatched' => 0]);

    $step->refresh();

    expect($step->status)->toBe(MigrationStepStatus::Running)
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Running)
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Running)
        // The step was fenced all the same: its worker cannot send another statement.
        ->and(fn () => app(MigrationStateMachine::class)->beginStatement($step, 1, 'dead-worker'))->toThrow(InvalidMigrationTransition::class);

    // Next minute the answer is there.
    $this->canceller->shouldReceive('transactionStatus')->once()->andReturn(BackendCanceller::XACT_ABORTED);

    expect(reap()['settled'])->toBe(1);
})->with([
    'in progress' => [BackendCanceller::XACT_IN_PROGRESS],
    'unreachable' => [null],
]);

test('a PostgreSQL transaction whose session is still there is ended first', function () {
    [, , $step] = orphanedStep(['pg_xid' => '4715']);

    $this->canceller->shouldReceive('sessionExists')->andReturn(true, true, false);
    $this->canceller->shouldReceive('terminate')->once()->with(Mockery::any(), 4242, '2026-11-30 10:00:00+00')->andReturnTrue();
    $this->canceller->shouldNotReceive('cancel');
    $this->canceller->shouldReceive('transactionStatus')->once()->andReturn(BackendCanceller::XACT_ABORTED);

    expect(reap()['settled'])->toBe(1)
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied);
});

test('a statement that was running when the worker died is unknown, and its session is cancelled', function () {
    [$world, $run, $step] = orphanedStep(['pg_xid' => null], 'mysql', MigrationTxMode::PerStatement);
    statementOf($step, 1, MigrationStatementStatus::Succeeded);
    statementOf($step, 2, MigrationStatementStatus::Started);

    // Seen alive, cancelled, then gone.
    $this->canceller->shouldReceive('sessionExists')->andReturn(true, false);
    $this->canceller->shouldReceive('cancel')->once()->with(Mockery::any(), 4242, '2026-11-30 10:00:00+00')->andReturnTrue();
    $this->canceller->shouldNotReceive('transactionStatus');

    expect(reap()['settled'])->toBe(1);

    $step->refresh();
    $target = $world->target->fresh();

    expect($step->status)->toBe(MigrationStepStatus::Unknown)
        ->and($step->error_message)->toContain('statement 2')
        // What succeeded before stays recorded as it was.
        ->and($step->statements->pluck('status.value')->all())->toBe(['succeeded', 'unknown'])
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Failed)
        ->and($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->locked_reason)->toBe(MigrationLockReason::Unknown)
        ->and(app(ConnectionMigrationSlot::class)->holder($world->connection->id))->toBeNull();

    $unknown = AuditLog::where('action', 'migration_run.step_unknown')->sole()->metadata;

    expect($unknown)->toMatchArray(['step_id' => $step->id, 'statement' => 2, 'applied_statements' => 1, 'settled_by' => 'reaper']);
});

test('a session that cannot be stopped keeps the connection slot, but the step is settled unknown', function () {
    [$world, , $step] = orphanedStep([], 'mysql', MigrationTxMode::PerStatement);
    statementOf($step, 1, MigrationStatementStatus::Started);

    $this->canceller->shouldReceive('sessionExists')->andReturn(true, true);
    $this->canceller->shouldReceive('cancel')->once()->andReturnFalse();

    reap();

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Unknown)
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Locked)
        ->and(app(ConnectionMigrationSlot::class)->holder($world->connection->id))->toBe($step->id)
        ->and(AuditLog::where('action', 'migration_run.step_unknown')->sole()->metadata['session'])->toBe('alive');
});

test('a session nobody could look at keeps the connection slot: a statement may still run', function () {
    [$world, , $step] = orphanedStep(['backend_pid' => null], 'mysql', MigrationTxMode::PerStatement);
    statementOf($step, 1, MigrationStatementStatus::Started);

    $this->canceller->shouldNotReceive('sessionExists');
    $this->canceller->shouldNotReceive('cancel');

    reap();

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Unknown)
        ->and(app(ConnectionMigrationSlot::class)->holder($world->connection->id))->toBe($step->id)
        ->and(AuditLog::where('action', 'migration_run.step_unknown')->sole()->metadata['session'])->toBe('unknown');
});

test('statements that succeeded before the worker died make the step partial', function () {
    [$world, , $step] = orphanedStep([], 'mysql', MigrationTxMode::PerStatement);
    $world->migrations[1]->forceFill(['up_sql' => 'ALTER TABLE t ADD COLUMN a INT; ALTER TABLE t ADD COLUMN b INT; ALTER TABLE t ADD COLUMN c INT'])->save();
    statementOf($step, 1, MigrationStatementStatus::Succeeded);

    $this->canceller->shouldReceive('sessionExists')->andReturnFalse();

    reap();

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Partial)
        ->and($step->fresh()->statements->first()->status)->toBe(MigrationStatementStatus::Succeeded)
        ->and($world->target->fresh()->locked_reason)->toBe(MigrationLockReason::Interrupted)
        ->and(AuditLog::where('action', 'migration_run.step_failed')->sole()->metadata)->toMatchArray(['outcome' => 'partial', 'applied_statements' => 1]);
});

test('every statement succeeded and the worker died before writing the outcome: applied, from the records, target locked', function () {
    [$world, $run, $step] = orphanedStep([], 'mysql', MigrationTxMode::PerStatement);
    $world->migrations[1]->forceFill(['up_sql' => 'ALTER TABLE t ADD COLUMN a INT; ALTER TABLE t ADD COLUMN b INT'])->save();
    statementOf($step, 1, MigrationStatementStatus::Succeeded);
    statementOf($step, 2, MigrationStatementStatus::Succeeded);

    $this->canceller->shouldReceive('sessionExists')->andReturnFalse();

    reap();

    $target = $world->target->fresh();

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Applied)
        ->and($step->fresh()->error_message)->toBeNull()
        ->and(app(MigrationLedger::class)->applied($target)->pluck('sequence')->all())->toBe([1])
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Failed)
        ->and($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->locked_reason)->toBe(MigrationLockReason::Interrupted)
        ->and(AuditLog::where('action', 'migration_run.step_verified')->sole()->metadata)->toMatchArray(['proof' => 'statements', 'xid' => null])
        ->and(AuditLog::where('action', 'migration_run.step_failed')->count())->toBe(0);
});

test('a rollback step proved applied takes its migration out of the ledger', function (string $proof) {
    [$world, $run, $rollback] = orphanedStep(
        // A rollback step carries no transaction mode: the worker decides it from the script when it runs.
        ($proof === 'xact' ? ['status' => MigrationStepStatus::Committing, 'pg_xid' => '4800'] : []) + ['tx_mode' => null],
        $proof === 'xact' ? 'pgsql' : 'mysql',
        $proof === 'xact' ? MigrationTxMode::Transactional : MigrationTxMode::PerStatement,
    );

    // The migration was applied by an earlier apply run; this run rolls it back.
    $applyRun = MigrationRun::factory()->create([
        'project_id' => $world->project->id,
        'connection_id' => $world->connection->id,
        'status' => MigrationRunStatus::Succeeded,
        'finished_at' => now()->subDay(),
    ]);
    $applied = MigrationStep::factory()->applied()->create([
        'run_id' => $applyRun->id,
        'migration_id' => $world->migrations[1]->id,
        'sequence' => 1,
    ]);
    $run->forceFill(['kind' => 'rollback'])->save();
    $world->migrations[1]->forceFill(['down_sql' => 'DROP TABLE t1'])->save();

    expect(app(MigrationLedger::class)->applied($world->target)->pluck('id')->all())->toBe([$applied->id]);

    $this->canceller->shouldReceive('sessionExists')->andReturnFalse();

    if ($proof === 'xact') {
        $this->canceller->shouldReceive('transactionStatus')->once()->andReturn(BackendCanceller::XACT_COMMITTED);
    } else {
        statementOf($rollback, 1, MigrationStatementStatus::Succeeded);
    }

    reap();

    expect($rollback->fresh()->status)->toBe(MigrationStepStatus::Applied)
        ->and($applied->fresh()->rolled_back_at)->not->toBeNull()
        // The target no longer has it, and the ledger says so: it is pending again.
        ->and(app(MigrationLedger::class)->applied($world->target))->toHaveCount(0)
        ->and(app(MigrationLedger::class)->pending($world->target)->pluck('sequence')->all())->toBe([1, 2])
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Locked);
})->with(['pg_xact_status' => ['xact'], 'statement records' => ['statements']]);

test('a rollback step without a mode or xid is classified from its script, and one that cannot be is unknown', function () {
    // A transactional script, no statement sent: nothing reached the target.
    [$world, , $step] = orphanedStep(['tx_mode' => null, 'pg_xid' => null]);
    $world->migrations[1]->forceFill(['up_sql' => 'ALTER TABLE t ADD COLUMN a INT'])->save();

    $this->canceller->shouldReceive('sessionExists')->andReturnFalse();

    reap();

    expect($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied);

    // No script to classify.
    [$world, , $other] = orphanedStep(['tx_mode' => null, 'pg_xid' => null]);
    $world->migrations[1]->forceFill(['up_sql' => ' '])->save();
    statementOf($other, 1, MigrationStatementStatus::Succeeded);

    reap();

    expect($other->fresh()->status)->toBe(MigrationStepStatus::Unknown);
});

test('a worker that died before its first statement left nothing on the target', function () {
    [, , $step] = orphanedStep([], 'mysql', MigrationTxMode::PerStatement);

    $this->canceller->shouldReceive('sessionExists')->andReturnFalse();

    reap();

    expect($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied);
});

test('a CONCURRENTLY statement that stopped midway comes with the INVALID index warning', function () {
    [$world, , $step] = orphanedStep([], 'pgsql', MigrationTxMode::NonTransactional);
    $world->migrations[1]->forceFill(['up_sql' => 'CREATE INDEX CONCURRENTLY i ON t (c)'])->save();
    statementOf($step, 1, MigrationStatementStatus::Started);

    $this->canceller->shouldReceive('sessionExists')->andReturnFalse();

    reap();

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Unknown)
        ->and($step->fresh()->error_message)->toContain('INVALID index');
});

test('a step another reaper pass or the worker already settled is left alone', function () {
    [, , $step] = orphanedStep();
    $step->forceFill(['status' => MigrationStepStatus::Applied, 'finished_at' => now()])->save();

    $this->canceller->shouldNotReceive('sessionExists');

    expect(reap())->toBe(['settled' => 0, 'deferred' => 0, 'redispatched' => 0]);
});

test('a failure on one step does not stop the others', function () {
    [, , $broken] = orphanedStep(['pg_xid' => '1']);
    [$world, , $fine] = orphanedStep([], 'mysql', MigrationTxMode::PerStatement);

    $calls = 0;
    $this->canceller->shouldReceive('sessionExists')->andReturnUsing(function () use (&$calls) {
        if (++$calls === 1) {
            throw new RuntimeException('boom');
        }

        return false;
    });

    $result = reap();

    expect($result['deferred'])->toBe(1)
        ->and($result['settled'])->toBe(1)
        ->and($broken->fresh()->status)->toBe(MigrationStepStatus::Running)
        ->and($fine->fresh()->status)->toBe(MigrationStepStatus::NotApplied);
});

// --- R3: failed() --------------------------------------------------------------

test('R3: a job that failed settles its own step at once, with no wait for the lease', function () {
    [$world, $run, $step] = orphanedStep(
        ['worker_id' => ApplyMigrationStep::workerId(), 'heartbeat_at' => now(), 'lease_expires_at' => now()->addHour()],
        'mysql',
        MigrationTxMode::PerStatement,
    );
    statementOf($step, 1, MigrationStatementStatus::Started);

    $this->canceller->shouldReceive('sessionExists')->andReturn(true, false);
    $this->canceller->shouldReceive('cancel')->once()->andReturnTrue();

    (new ApplyMigrationStep($step))->failed(new RuntimeException('timed out'));

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Unknown)
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Failed)
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Locked)
        ->and(AuditLog::where('action', 'migration_run.step_unknown')->sole()->metadata['settled_by'])->toBe('job_failed');
});

test('R3: a failed job does not take the step of a live worker', function () {
    [, , $step] = orphanedStep(['worker_id' => 'someone-else', 'heartbeat_at' => now(), 'lease_expires_at' => now()->addHour()]);

    (new ApplyMigrationStep($step))->failed(new RuntimeException('exceeded attempts'));

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Running);
});

test('a failed job whose step is still pending does nothing', function () {
    [, , $step] = orphanedStep(['status' => MigrationStepStatus::Pending]);

    (new ApplyMigrationStep($step))->failed(null);

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Pending);
});

test('failed() never throws, whatever the target does', function () {
    [, , $step] = orphanedStep(['worker_id' => ApplyMigrationStep::workerId(), 'pg_xid' => '9']);

    $this->canceller->shouldReceive('sessionExists')->andThrow(new RuntimeException('target down'));

    (new ApplyMigrationStep($step))->failed(new RuntimeException('timed out'));

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Running);
});

// --- R4: the chain broke ---------------------------------------------------------

/** A run whose first step applied $finishedAgo seconds ago and whose second is pending, nobody running. */
function brokenChain(int $finishedAgo = 300): array
{
    [$world, $run, $first] = orphanedStep();
    $first->forceFill(['status' => MigrationStepStatus::Applied, 'finished_at' => now()->subSeconds($finishedAgo)])->save();
    app(ConnectionMigrationSlot::class)->release($first->id);

    return [$world, $run, $first, $run->steps()->where('sequence', 2)->sole()];
}

test('R4: the next step of a run that stopped after an applied step is handed out again, once', function () {
    [$world, , , $second] = brokenChain();

    expect(reap()['redispatched'])->toBe(1)
        ->and($world->dispatcher->dispatched)->toBe([$second->id]);

    // The copy may still wait in the queue: the next passes do not pile up more.
    expect(reap()['redispatched'])->toBe(0)
        ->and($world->dispatcher->dispatched)->toBe([$second->id]);
});

test('R4: a chain that is only seconds old is left to the worker', function () {
    [$world] = brokenChain(finishedAgo: 20);

    expect(reap()['redispatched'])->toBe(0)
        ->and($world->dispatcher->dispatched)->toBe([]);
});

test('R4: nothing is handed out behind a step that did not apply', function (MigrationStepStatus $first) {
    [$world, , $firstStep] = brokenChain();
    $firstStep->forceFill(['status' => $first])->save();

    expect(reap()['redispatched'])->toBe(0)
        ->and($world->dispatcher->dispatched)->toBe([]);
})->with([
    'not applied' => [MigrationStepStatus::NotApplied],
    'unknown' => [MigrationStepStatus::Unknown],
]);

test('R4: a run that no longer holds its target is not woken', function () {
    [$world, $run] = brokenChain();
    $world->target->forceFill(['state' => MigrationTargetState::Locked, 'active_run_id' => null])->save();

    expect(reap()['redispatched'])->toBe(0);
});

// --- the command ---------------------------------------------------------------

test('the command is scheduled every minute without overlapping', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains($event->command, 'migrations:reap'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('* * * * *')
        ->and($events->first()->withoutOverlapping)->toBeTrue();
});

test('with the feature off the command does nothing and succeeds', function () {
    config(['queryproxy.migrations.enabled' => false]);
    [, , $step] = orphanedStep();

    $this->canceller->shouldNotReceive('sessionExists');

    $this->artisan('migrations:reap')->assertSuccessful()->doesntExpectOutputToContain('Settled');

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Running)
        ->and($step->fresh()->lease_expires_at->isPast())->toBeTrue()
        ->and(AuditLog::count())->toBe(0);
});

test('with the feature on the command reaps and reports', function () {
    [, , $step] = orphanedStep(['pg_xid' => null]);

    $this->canceller->shouldReceive('sessionExists')->andReturnFalse();

    $this->artisan('migrations:reap')->expectsOutputToContain('Settled 1 step(s)')->assertSuccessful();

    expect($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied);
});
