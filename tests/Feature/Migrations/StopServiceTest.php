<?php

use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationStopMode;
use App\Enums\MigrationTargetState;
use App\Models\AuditLog;
use App\Models\MigrationRun;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use App\Notifications\MigrationRunFinished;
use App\Notifications\MigrationTargetLocked;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Connections\DynamicConnectionFactory;
use App\Services\Execution\BackendCanceller;
use App\Services\Migrations\ConnectionMigrationSlot;
use App\Services\Migrations\MigrationExecutor;
use App\Services\Migrations\MigrationRunService;
use App\Services\Migrations\MigrationStopService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Support\MigrationLocks;
use Tests\Support\MigrationRunWorld;

/*
 * Asking a run to stop (ADR-031, K-5): who may, what the request writes and
 * signals, and the part of the stop that needs no target session (a stop asked
 * for before the migration started). What happens on a real target, between and
 * during statements, is in tests/Integration/Migrations/StopTest.php.
 */

beforeEach(function () {
    Notification::fake();

    $this->canceller = Mockery::mock(BackendCanceller::class);
    $this->instance(BackendCanceller::class, $this->canceller);
});

/**
 * A run that is running on its target, its first step running too.
 *
 * @return array{0: MigrationRunWorld, 1: MigrationRun, 2: MigrationStep}
 */
function runningRun(): array
{
    $world = MigrationRunWorld::make(2);
    $run = $world->pendingRun(from: 1, to: 2);
    $run->forceFill(['status' => MigrationRunStatus::Running, 'started_at' => now()])->save();
    $world->target->forceFill(['state' => MigrationTargetState::Running])->save();

    $step = MigrationStep::factory()->create([
        'run_id' => $run->id,
        'migration_id' => $world->migrations[1]->id,
        'status' => MigrationStepStatus::Running,
        'backend_pid' => 4242,
        'backend_session' => '2026-11-30 10:00:00+00',
        'worker_id' => 'w',
        'heartbeat_at' => now(),
        'lease_expires_at' => now()->addMinutes(10),
    ]);

    return [$world, $run->refresh(), $step];
}

function stopStatement(MigrationStep $step, MigrationStatementStatus $status = MigrationStatementStatus::Started): void
{
    $statement = new MigrationStatementExecution;
    $statement->forceFill(['step_id' => $step->id, 'ordinal' => 1, 'status' => $status, 'started_at' => now()])->save();
}

test('the requester, a dba of the team and a system admin may stop; nobody else', function () {
    [$world, $run] = runningRun();

    foreach (['reader', 'auditor'] as $who) {
        expect(fn () => app(MigrationStopService::class)->request($run, $world->{$who}, MigrationStopMode::AfterStatement))
            ->toThrow(AuthorizationException::class);
    }

    expect($run->fresh()->stop_requested_at)->toBeNull();

    foreach (['writer', 'dba', 'admin'] as $who) {
        [$world, $run] = runningRun();

        app(MigrationStopService::class)->request($run, $world->{$who}, MigrationStopMode::AfterStatement);

        expect($run->fresh()->stop_requested_by)->toBe($world->{$who}->id);
    }
});

test('a request after the current statement is recorded and audited without signalling the target', function () {
    [$world, $run, $step] = runningRun();
    stopStatement($step);

    $this->canceller->shouldNotReceive('cancel');

    $stopped = app(MigrationStopService::class)->request($run, $world->dba, MigrationStopMode::AfterStatement);

    expect($stopped->run->stop_mode)->toBe(MigrationStopMode::AfterStatement)
        ->and($stopped->run->stop_requested_at)->not->toBeNull()
        ->and($stopped->run->status)->toBe(MigrationRunStatus::Running)
        ->and($stopped->signalled)->toBeNull();

    $audit = AuditLog::where('action', 'migration_run.stop_requested')->sole();

    expect($audit->metadata)->toMatchArray(['run_id' => $run->id, 'mode' => 'after_statement'])
        ->and($audit->user_id)->toBe($world->dba->id)
        ->and(AuditLog::where('action', 'migration_run.stop_signalled')->count())->toBe(0);
});

test('a kill request cancels the statement that runs on the recorded target session', function () {
    [$world, $run, $step] = runningRun();
    stopStatement($step);

    $this->canceller->shouldReceive('cancel')
        ->withArgs(fn ($connection, $pid, $token) => $connection->id === $world->connection->id && $pid === 4242 && $token === '2026-11-30 10:00:00+00')
        ->atLeast()->once()
        ->andReturnUsing(function (): bool {
            // The request is on record before the target hears of it.
            expect(AuditLog::where('action', 'migration_run.stop_requested')->count())->toBe(1);

            return true;
        });

    $result = app(MigrationStopService::class)->request($run, $world->dba, MigrationStopMode::Kill);

    expect($result->signalled)->toBeTrue()
        ->and($run->fresh()->stop_mode)->toBe(MigrationStopMode::Kill)
        ->and(AuditLog::where('action', 'migration_run.stop_requested')->sole()->metadata)->toMatchArray(['mode' => 'kill'])
        ->and(AuditLog::where('action', 'migration_run.stop_signalled')->sole()->metadata)->toMatchArray(['run_id' => $run->id, 'signalled' => true]);
});

test('a kill whose signal did not reach the target is reported and can be asked for again', function () {
    [$world, $run, $step] = runningRun();
    stopStatement($step);
    $service = app(MigrationStopService::class);

    $delivered = false;
    $this->canceller->shouldReceive('cancel')->andReturnUsing(function () use (&$delivered): bool {
        return $delivered;
    });

    $first = $service->request($run, $world->dba, MigrationStopMode::Kill);

    expect($first->signalled)->toBeFalse()
        ->and($first->signalFailed())->toBeTrue();

    $delivered = true;
    $second = $service->request($run->fresh(), $world->writer, MigrationStopMode::Kill);

    expect($second->signalled)->toBeTrue()
        // The request stays the one that was made first; the repeat is its own audit entry.
        ->and($run->fresh()->stop_requested_by)->toBe($world->dba->id)
        ->and(AuditLog::where('action', 'migration_run.stop_requested')->latest('id')->first()->metadata)->toMatchArray(['mode' => 'kill', 'repeated' => true])
        ->and(AuditLog::where('action', 'migration_run.stop_signalled')->orderBy('id')->get()->pluck('metadata.signalled')->all())->toBe([false, true]);

    // Asking to stop after the statement does not weaken it, and without a running statement there is nothing to repeat.
    expect(fn () => $service->request($run->fresh(), $world->dba, MigrationStopMode::AfterStatement))->toThrow(ValidationException::class);

    MigrationStatementExecution::query()->where('step_id', $step->id)->update(['status' => MigrationStatementStatus::Succeeded->value]);

    expect(fn () => $service->request($run->fresh(), $world->dba, MigrationStopMode::Kill))->toThrow(ValidationException::class);
});

test('a queued run that is stopped does not wait for the connection slot', function () {
    [$world, $run, $step] = queuedRun();

    // Another migration of this connection is running under the slot.
    app(ConnectionMigrationSlot::class)->acquire($world->connection->id, 999999, 600);
    $this->partialMock(DynamicConnectionFactory::class, fn ($mock) => $mock->shouldNotReceive('configure'));

    app(MigrationStopService::class)->request($run, $world->dba, MigrationStopMode::AfterStatement);

    expect(app(MigrationExecutor::class)->execute($step, 'worker'))->toBeTrue()
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Stopped)
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        // The other migration keeps its slot.
        ->and(app(ConnectionMigrationSlot::class)->holder($world->connection->id))->toBe(999999);
});

test('a kill request with no statement running only records the request', function () {
    [$world, $run] = runningRun();

    $this->canceller->shouldNotReceive('cancel');

    app(MigrationStopService::class)->request($run, $world->dba, MigrationStopMode::Kill);

    expect($run->fresh()->stop_mode)->toBe(MigrationStopMode::Kill)
        ->and(AuditLog::where('action', 'migration_run.stop_requested')->sole()->metadata)->not->toHaveKey('signalled');
});

test('a step that is committing is not signalled', function () {
    [$world, $run, $step] = runningRun();
    stopStatement($step, MigrationStatementStatus::Succeeded);
    $step->forceFill(['status' => MigrationStepStatus::Committing])->save();

    $this->canceller->shouldNotReceive('cancel');

    app(MigrationStopService::class)->request($run, $world->dba, MigrationStopMode::Kill);

    expect($run->fresh()->stop_mode)->toBe(MigrationStopMode::Kill);
});

test('a second request may only make the first one stronger', function () {
    [$world, $run] = runningRun();
    $service = app(MigrationStopService::class);

    $service->request($run, $world->dba, MigrationStopMode::AfterStatement);

    expect(fn () => $service->request($run->fresh(), $world->dba, MigrationStopMode::AfterStatement))->toThrow(ValidationException::class);

    $service->request($run->fresh(), $world->writer, MigrationStopMode::Kill);

    expect($run->fresh()->stop_mode)->toBe(MigrationStopMode::Kill)
        ->and($run->fresh()->stop_requested_by)->toBe($world->writer->id)
        ->and(AuditLog::where('action', 'migration_run.stop_requested')->latest('id')->first()->metadata)->toMatchArray(['mode' => 'kill', 'escalated' => true]);

    expect(fn () => $service->request($run->fresh(), $world->dba, MigrationStopMode::AfterStatement))->toThrow(ValidationException::class)
        ->and(fn () => $service->request($run->fresh(), $world->dba, MigrationStopMode::Kill))->toThrow(ValidationException::class);
});

test('only a queued or running run can be stopped, and a system admin does not change that', function () {
    $world = MigrationRunWorld::make(2);
    $run = $world->pendingRun();

    expect(fn () => app(MigrationStopService::class)->request($run, $world->dba, MigrationStopMode::Kill))->toThrow(AuthorizationException::class)
        ->and(fn () => app(MigrationStopService::class)->request($run, $world->admin, MigrationStopMode::Kill))->toThrow(ValidationException::class);

    $run->forceFill(['status' => MigrationRunStatus::Succeeded])->save();

    expect(fn () => app(MigrationStopService::class)->request($run, $world->admin, MigrationStopMode::Kill))->toThrow(ValidationException::class)
        ->and($run->fresh()->stop_requested_at)->toBeNull();
});

/**
 * An approved run, queued with its first step pending and nothing run.
 *
 * @return array{0: MigrationRunWorld, 1: MigrationRun, 2: MigrationStep}
 */
function queuedRun(): array
{
    $world = MigrationRunWorld::make(2);
    $run = app(MigrationRunService::class)->requestApply($world->target, $world->writer);
    app(MigrationRunApprovalService::class)->approve($run, $world->dba);

    return [$world, $run->refresh(), $run->steps()->first()];
}

test('a stop asked for before the migration started ends the run clean and the target is ready again', function () {
    [$world, $run, $step] = queuedRun();

    $this->partialMock(DynamicConnectionFactory::class, fn ($mock) => $mock->shouldNotReceive('configure'));

    app(MigrationStopService::class)->request($run, $world->writer, MigrationStopMode::AfterStatement);

    expect(app(MigrationExecutor::class)->execute($step, 'worker'))->toBeTrue();

    $target = $world->target->fresh();
    $audit = AuditLog::where('action', 'migration_run.stopped')->sole();

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Stopped)
        ->and($run->fresh()->finished_at)->not->toBeNull()
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($target->state)->toBe(MigrationTargetState::Ready)
        ->and($target->active_run_id)->toBeNull()
        ->and($target->locked_step_id)->toBeNull()
        // The second migration never started either.
        ->and($run->steps()->where('sequence', 2)->sole()->status)->toBe(MigrationStepStatus::Pending)
        ->and($audit->metadata)->toMatchArray(['mode' => 'after_statement', 'outcome' => 'not_applied', 'target' => 'ready', 'applied_statements' => 0])
        ->and($audit->user_id)->toBe($world->writer->id)
        ->and(AuditLog::where('action', 'migration_target.locked')->count())->toBe(0)
        ->and(app(ConnectionMigrationSlot::class)->acquire($world->connection->id, 999999, 60))->toBeTrue();

    Notification::assertSentTo($world->writer, MigrationRunFinished::class);
    Notification::assertNotSentTo($world->dba, MigrationTargetLocked::class);

    // Nothing locked it: a new run opens at once.
    expect(app(MigrationRunService::class)->requestApply($world->target, $world->writer)->from_sequence)->toBe(1);
});

test('a retry run that is stopped on the migration it retries leaves the target locked as it was found', function () {
    $world = MigrationRunWorld::make(2);
    [$previous] = MigrationLocks::lock($world, MigrationStepStatus::Unknown, toSequence: 2, statements: [
        1 => MigrationStatementStatus::Unknown,
    ]);

    $retry = app(MigrationRunService::class)->requestRetry($world->target, $world->dba);
    app(MigrationRunApprovalService::class)->approve($retry, $world->otherDba);
    $step = $retry->steps()->first();

    $this->partialMock(DynamicConnectionFactory::class, fn ($mock) => $mock->shouldNotReceive('configure'));

    app(MigrationStopService::class)->request($retry->refresh(), $world->dba, MigrationStopMode::AfterStatement);
    app(MigrationExecutor::class)->execute($step, 'worker');

    $target = $world->target->fresh();

    expect($retry->fresh()->status)->toBe(MigrationRunStatus::Stopped)
        // The attempt it retries ended unknown and this one sent nothing: "not applied" would claim too much.
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::Unknown)
        ->and($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->locked_reason)->toBe(MigrationLockReason::Cancelled)
        ->and($target->locked_step_id)->toBe($step->id)
        ->and($target->active_run_id)->toBeNull()
        ->and(AuditLog::where('action', 'migration_run.stopped')->sole()->metadata)->toMatchArray(['target' => 'locked'])
        ->and(AuditLog::where('action', 'migration_target.locked')->sole()->metadata)->toMatchArray(['reason' => 'cancelled']);

    Notification::assertSentTo($world->dba, MigrationTargetLocked::class);
});
