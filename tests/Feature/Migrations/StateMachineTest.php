<?php

use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Enums\ProjectMigrationStatus;
use App\Models\MigrationRun;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Services\Migrations\InvalidMigrationTransition;
use App\Services\Migrations\MigrationStateMachine;

/**
 * A target with a pending run on the same (project, connection) pair.
 *
 * @return array{0: MigrationTarget, 1: MigrationRun}
 */
function targetWithRun(array $runAttributes = []): array
{
    $target = MigrationTarget::factory()->create();
    $run = MigrationRun::factory()->create([
        'project_id' => $target->project_id,
        'connection_id' => $target->connection_id,
        ...$runAttributes,
    ]);

    return [$target, $run];
}

function runningTargetWithStep(): array
{
    [$target, $run] = targetWithRun();
    $machine = app(MigrationStateMachine::class);

    expect($machine->claimTarget($target, $run))->toBeTrue()
        ->and($machine->startTarget($target, $run))->toBeTrue();

    $step = MigrationStep::factory()->create(['run_id' => $run->id]);

    return [$target, $run, $step];
}

test('of two claims on the same pair only one wins', function () {
    [$target, $first] = targetWithRun();
    $second = MigrationRun::factory()->create([
        'project_id' => $target->project_id,
        'connection_id' => $target->connection_id,
    ]);
    $machine = app(MigrationStateMachine::class);

    // Two workers that read the same row before either wrote: the stale copies
    // both think the pair is free, so only the conditional UPDATE can decide.
    $seenByFirst = MigrationTarget::find($target->id);
    $seenBySecond = MigrationTarget::find($target->id);

    expect($machine->claimTarget($seenByFirst, $first))->toBeTrue()
        ->and($machine->claimTarget($seenBySecond, $second))->toBeFalse()
        ->and($target->fresh()->active_run_id)->toBe($first->id)
        ->and($target->fresh()->version)->toBe(1);
});

test('a pair that is locked cannot be claimed by an ordinary run but can by a retry run', function () {
    $target = MigrationTarget::factory()->locked()->create();
    $ordinary = MigrationRun::factory()->create(['project_id' => $target->project_id, 'connection_id' => $target->connection_id]);
    $retry = MigrationRun::factory()->create([
        'project_id' => $target->project_id,
        'connection_id' => $target->connection_id,
        'retry_of_run_id' => $ordinary->id,
    ]);
    $machine = app(MigrationStateMachine::class);

    expect($machine->claimTarget($target, $ordinary))->toBeFalse()
        ->and($machine->claimTarget($target, $retry))->toBeTrue()
        ->and($target->fresh()->state)->toBe(MigrationTargetState::Locked)
        ->and($target->fresh()->active_run_id)->toBe($retry->id);

    // The retry run starts: locked to running, the lock details are gone.
    expect($machine->startTarget($target, $retry))->toBeTrue()
        ->and($target->fresh()->state)->toBe(MigrationTargetState::Running)
        ->and($target->fresh()->locked_reason)->toBeNull();
});

test('a run of another pair cannot be claimed against this target', function () {
    [$target] = targetWithRun();
    $foreign = MigrationRun::factory()->create();

    app(MigrationStateMachine::class)->claimTarget($target, $foreign);
})->throws(InvalidArgumentException::class);

test('a released claim frees the pair for the next run', function () {
    [$target, $run] = targetWithRun();
    $next = MigrationRun::factory()->create(['project_id' => $target->project_id, 'connection_id' => $target->connection_id]);
    $machine = app(MigrationStateMachine::class);

    $machine->claimTarget($target, $run);

    expect($machine->releaseTarget($target, $next))->toBeFalse()
        ->and($machine->releaseTarget($target, $run))->toBeTrue()
        ->and($machine->claimTarget($target, $next))->toBeTrue();
});

test('a started target finishes ready, or locks with a reason and the step that caused it', function () {
    [$target, $run, $step] = runningTargetWithStep();
    $machine = app(MigrationStateMachine::class);

    expect($machine->lockTarget($target, $run, MigrationLockReason::Unknown, $step))->toBeTrue()
        ->and($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->active_run_id)->toBeNull()
        ->and($target->locked_reason)->toBe(MigrationLockReason::Unknown)
        ->and($target->locked_step_id)->toBe($step->id)
        ->and($target->locked_at)->not->toBeNull();

    // Locked stays locked until a dba unlocks it.
    expect($machine->finishTarget($target, $run))->toBeFalse()
        ->and($machine->unlockTarget($target))->toBeTrue()
        ->and($target->state)->toBe(MigrationTargetState::Ready)
        ->and($target->locked_reason)->toBeNull();

    [$other, $otherRun] = targetWithRun();
    $machine->claimTarget($other, $otherRun);
    $machine->startTarget($other, $otherRun);

    expect($machine->finishTarget($other, $otherRun))->toBeTrue()
        ->and($other->state)->toBe(MigrationTargetState::Ready)
        ->and($other->active_run_id)->toBeNull();
});

test('a lock cannot be lifted while a retry run holds the pair', function () {
    $target = MigrationTarget::factory()->locked()->create();
    $failed = MigrationRun::factory()->create(['project_id' => $target->project_id, 'connection_id' => $target->connection_id]);
    $retry = MigrationRun::factory()->create([
        'project_id' => $target->project_id,
        'connection_id' => $target->connection_id,
        'retry_of_run_id' => $failed->id,
    ]);
    $machine = app(MigrationStateMachine::class);

    $machine->claimTarget($target, $retry);

    expect($machine->unlockTarget($target))->toBeFalse()
        ->and($target->fresh()->state)->toBe(MigrationTargetState::Locked);
});

test('a target that is not running cannot be locked', function () {
    [$target, $run] = targetWithRun();
    $machine = app(MigrationStateMachine::class);
    $machine->claimTarget($target, $run);

    expect($machine->lockTarget($target, $run, MigrationLockReason::Failed))->toBeFalse()
        ->and($target->fresh()->state)->toBe(MigrationTargetState::Ready);
});

test('a step is claimed once, and only while its run holds a running target', function () {
    [$target, $run] = targetWithRun();
    $step = MigrationStep::factory()->create(['run_id' => $run->id]);
    $machine = app(MigrationStateMachine::class);

    // The pair is not running yet: nothing to claim.
    expect($machine->claimStep($step, 'worker-a', 60))->toBeFalse();

    $machine->claimTarget($target, $run);
    $machine->startTarget($target, $run);

    $copyOne = MigrationStep::find($step->id);
    $copyTwo = MigrationStep::find($step->id);

    // The same job delivered twice: the second delivery ends without running anything.
    expect($machine->claimStep($copyOne, 'worker-a', 60))->toBeTrue()
        ->and($machine->claimStep($copyTwo, 'worker-b', 60))->toBeFalse()
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::Running)
        ->and($step->fresh()->worker_id)->toBe('worker-a')
        ->and($step->fresh()->lease_expires_at)->not->toBeNull();
});

test('a step of a run that no longer holds the target is not claimed', function () {
    [$target, $run, $step] = runningTargetWithStep();
    $machine = app(MigrationStateMachine::class);

    $machine->lockTarget($target, $run, MigrationLockReason::Failed);

    expect($machine->claimStep($step, 'worker-a', 60))->toBeFalse()
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::Pending);
});

test('a transition whose expected status no longer holds changes nothing and reports the lost race', function () {
    [, $run] = targetWithRun();
    $machine = app(MigrationStateMachine::class);

    $stale = MigrationRun::find($run->id);

    expect($machine->transitionRun($run, MigrationRunStatus::Pending, MigrationRunStatus::Approved, ['reviewed_by' => $run->requested_by]))->toBeTrue();

    // A second decision from a stale copy ("pending" in memory, "approved" in the database).
    expect($machine->transitionRun($stale, MigrationRunStatus::Pending, MigrationRunStatus::Rejected, ['rejection_reason' => 'late']))->toBeFalse()
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Approved)
        ->and($run->fresh()->rejection_reason)->toBeNull();
});

test('a run stamps its start and finish times', function () {
    [, $run] = targetWithRun(['status' => MigrationRunStatus::Queued]);
    $machine = app(MigrationStateMachine::class);

    $machine->transitionRun($run, MigrationRunStatus::Queued, MigrationRunStatus::Running);
    expect($run->started_at)->not->toBeNull()->and($run->finished_at)->toBeNull();

    $machine->transitionRun($run, MigrationRunStatus::Running, MigrationRunStatus::Succeeded);
    expect($run->finished_at)->not->toBeNull();
});

test('a step stamps its finish time and keeps the outcome columns of the same write', function () {
    [, , $step] = runningTargetWithStep();
    $machine = app(MigrationStateMachine::class);
    $machine->claimStep($step, 'worker-a', 60);

    $machine->transitionStep($step, MigrationStepStatus::Running, MigrationStepStatus::Committing, ['pg_xid' => '12345']);
    $machine->transitionStep($step, MigrationStepStatus::Committing, MigrationStepStatus::Applied);

    expect($step->status)->toBe(MigrationStepStatus::Applied)
        ->and($step->pg_xid)->toBe('12345')
        ->and($step->finished_at)->not->toBeNull();
});

test('a transition that is not in the graph is refused', function (callable $attempt) {
    $attempt(app(MigrationStateMachine::class));
})->throws(InvalidMigrationTransition::class)->with([
    'a final run cannot run again' => [fn ($m) => $m->transitionRun(MigrationRun::factory()->create(['status' => MigrationRunStatus::Succeeded]), MigrationRunStatus::Succeeded, MigrationRunStatus::Running)],
    'a run cannot skip approval' => [fn ($m) => $m->transitionRun(MigrationRun::factory()->create(), MigrationRunStatus::Pending, MigrationRunStatus::Running)],
    'a rejected run cannot be approved' => [fn ($m) => $m->transitionRun(MigrationRun::factory()->create(['status' => MigrationRunStatus::Rejected]), [MigrationRunStatus::Pending, MigrationRunStatus::Rejected], MigrationRunStatus::Approved)],
    'an applied step cannot run again' => [fn ($m) => $m->transitionStep(MigrationStep::factory()->applied()->create(), MigrationStepStatus::Applied, MigrationStepStatus::Running)],
    'a pending step cannot be applied without running' => [fn ($m) => $m->transitionStep(MigrationStep::factory()->create(), MigrationStepStatus::Pending, MigrationStepStatus::Applied)],
    'a statement that failed cannot succeed' => [fn ($m) => $m->transitionStatement(MigrationStatementExecution::factory()->create(['status' => MigrationStatementStatus::Failed]), MigrationStatementStatus::Failed, MigrationStatementStatus::Succeeded)],
]);

test('the enums describe the graph the state machine enforces', function () {
    expect(MigrationTargetState::Ready->canTransitionTo(MigrationTargetState::Locked))->toBeFalse()
        ->and(MigrationTargetState::Locked->canTransitionTo(MigrationTargetState::Running))->toBeTrue()
        ->and(MigrationStepStatus::Partial->canTransitionTo(MigrationStepStatus::ResolvedApplied))->toBeTrue()
        ->and(MigrationStepStatus::Applied->canTransitionTo(MigrationStepStatus::ResolvedApplied))->toBeFalse()
        ->and(MigrationStepStatus::NotApplied->locksTarget())->toBeTrue()
        ->and(MigrationStepStatus::Applied->locksTarget())->toBeFalse()
        ->and(ProjectMigrationStatus::Draft->canTransitionTo(ProjectMigrationStatus::Withdrawn))->toBeFalse()
        ->and(MigrationRunStatus::open())->toBe([
            MigrationRunStatus::Pending, MigrationRunStatus::Approved, MigrationRunStatus::Queued, MigrationRunStatus::Running,
        ])
        ->and(MigrationRunKind::Rollback->writesLedger())->toBeFalse();
});

test('a statement is recorded as started before anything else, and never twice', function () {
    [, , $step] = runningTargetWithStep();
    $machine = app(MigrationStateMachine::class);
    $machine->claimStep($step, 'worker-a', 60);

    $execution = $machine->beginStatement($step, 1, 'worker-a');

    expect($execution->status)->toBe(MigrationStatementStatus::Started)
        ->and($execution->started_at)->not->toBeNull()
        ->and($step->fresh()->heartbeat_at)->not->toBeNull();

    expect(fn () => $machine->beginStatement($step, 1, 'worker-a'))->toThrow(InvalidMigrationTransition::class);
    expect(MigrationStatementExecution::where('step_id', $step->id)->count())->toBe(1);

    $machine->transitionStatement($execution, MigrationStatementStatus::Started, MigrationStatementStatus::Succeeded, ['affected_rows' => 7, 'duration_ms' => 42]);

    expect($execution->status)->toBe(MigrationStatementStatus::Succeeded)
        ->and($execution->affected_rows)->toBe(7)
        ->and($execution->finished_at)->not->toBeNull();
});

test('no statement starts on a step that is not running', function () {
    $step = MigrationStep::factory()->create();

    app(MigrationStateMachine::class)->beginStatement($step, 1, 'worker-a');
})->throws(InvalidMigrationTransition::class);

test('no statement starts once the reaper took the step, even from a stale copy', function () {
    [, , $step] = runningTargetWithStep();
    $machine = app(MigrationStateMachine::class);
    $machine->claimStep($step, 'worker-a', 60);

    // The worker still holds a copy that says "running"; the database says "unknown".
    $stale = MigrationStep::find($step->id);
    $machine->transitionStep($step, MigrationStepStatus::Running, MigrationStepStatus::Unknown);

    expect(fn () => $machine->beginStatement($stale, 1, 'worker-a'))->toThrow(InvalidMigrationTransition::class)
        ->and(MigrationStatementExecution::where('step_id', $step->id)->count())->toBe(0);
});

test('no statement starts for a worker that does not own the step', function () {
    [, , $step] = runningTargetWithStep();
    $machine = app(MigrationStateMachine::class);
    $machine->claimStep($step, 'worker-a', 60);

    expect(fn () => $machine->beginStatement($step, 1, 'worker-b'))->toThrow(InvalidMigrationTransition::class)
        ->and(MigrationStatementExecution::where('step_id', $step->id)->count())->toBe(0);
});

test('no statement starts once the lease of the step ran out', function () {
    [, , $step] = runningTargetWithStep();
    $machine = app(MigrationStateMachine::class);
    $machine->claimStep($step, 'worker-a', 60);

    $step->forceFill(['lease_expires_at' => now()->subSecond()])->save();

    expect(fn () => $machine->beginStatement($step, 1, 'worker-a'))->toThrow(InvalidMigrationTransition::class)
        ->and(MigrationStatementExecution::where('step_id', $step->id)->count())->toBe(0);
});

test('a step leaves the ledger once, when it is rolled back', function () {
    $step = MigrationStep::factory()->applied()->create();
    $pending = MigrationStep::factory()->create();
    $machine = app(MigrationStateMachine::class);

    expect($machine->markRolledBack($pending))->toBeFalse()
        ->and($machine->markRolledBack($step))->toBeTrue()
        ->and($step->rolled_back_at)->not->toBeNull()
        ->and($machine->markRolledBack($step))->toBeFalse();
});
