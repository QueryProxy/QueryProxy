<?php

use App\Enums\DbDriver;
use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationStopMode;
use App\Enums\MigrationTargetState;
use App\Enums\MigrationTxMode;
use App\Models\AuditLog;
use App\Models\MigrationRun;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Connections\DynamicConnectionFactory;
use App\Services\Migrations\MigrationChecksum;
use App\Services\Migrations\MigrationExecutor;
use App\Services\Migrations\MigrationLedger;
use App\Services\Migrations\MigrationResolutionService;
use App\Services\Migrations\MigrationResume;
use App\Services\Migrations\MigrationRunService;
use App\Services\Migrations\MigrationStopService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Support\MigrationLocks;
use Tests\Support\MigrationRunWorld;

/*
 * How a dba resolves a locked target (ADR-031, K-4): mark as applied, unlock a
 * proven one, retry. Who may, what each action writes, and what none of them
 * may do.
 */

beforeEach(fn () => Notification::fake());

function ledgerOf(MigrationRunWorld $world): array
{
    return app(MigrationLedger::class)->applied($world->target)->pluck('sequence')->all();
}

test('"mark as applied" enters the migration in the ledger by hand and unlocks the target', function (MigrationStepStatus $outcome) {
    $world = MigrationRunWorld::make();
    [$run, $step] = MigrationLocks::lock($world, $outcome);

    $resolved = app(MigrationResolutionService::class)->markApplied($world->target, $world->dba, note: 'Checked the table by hand');

    $target = $world->target->fresh();

    expect($resolved->status)->toBe(MigrationStepStatus::ResolvedApplied)
        ->and($step->fresh()->resolved_by)->toBe($world->dba->id)
        ->and($step->fresh()->resolved_at)->not->toBeNull()
        ->and(ledgerOf($world))->toBe([1])
        ->and($target->state)->toBe(MigrationTargetState::Ready)
        ->and($target->locked_step_id)->toBeNull()
        ->and($target->locked_reason)->toBeNull()
        ->and($target->active_run_id)->toBeNull()
        // The rest of the interrupted run did not run: it is pending again.
        ->and(app(MigrationLedger::class)->pending($world->target)->pluck('sequence')->all())->toBe([2, 3]);

    $audit = AuditLog::where('action', 'migration_run.step_resolved')->sole();

    expect($audit->metadata)->toMatchArray([
        'run_id' => $run->id,
        'step_id' => $step->id,
        'previous_outcome' => $outcome->value,
        'note' => 'Checked the table by hand',
    ])->and($audit->user_id)->toBe($world->dba->id);

    expect(AuditLog::where('action', 'migration_target.unlocked')->sole()->metadata)->toMatchArray(['via' => 'marked_applied', 'step_id' => $step->id]);
})->with([
    'not applied' => MigrationStepStatus::NotApplied,
    'partial' => MigrationStepStatus::Partial,
    'unknown' => MigrationStepStatus::Unknown,
]);

test('a rollback marked as applied takes its migration out of the ledger', function () {
    $world = MigrationRunWorld::make();
    $earlier = MigrationLocks::applyThrough($world, 2);
    [, $step] = MigrationLocks::lock($world, MigrationStepStatus::Unknown, MigrationRunKind::Rollback, sequence: 2);

    expect(ledgerOf($world))->toBe([1, 2]);

    app(MigrationResolutionService::class)->markApplied($world->target, $world->dba);

    expect(ledgerOf($world))->toBe([1])
        ->and(MigrationStep::query()->where('run_id', $earlier->id)->where('sequence', 2)->sole()->rolled_back_at)->not->toBeNull()
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::ResolvedApplied)
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Ready);
});

test('only a dba of the team and a system admin resolve; the requester of the failed run does not', function () {
    $world = MigrationRunWorld::make();
    MigrationLocks::lock($world);

    foreach (['writer', 'reader', 'auditor'] as $who) {
        expect(fn () => app(MigrationResolutionService::class)->markApplied($world->target, $world->{$who}))
            ->toThrow(AuthorizationException::class);
        expect(fn () => app(MigrationRunService::class)->requestRetry($world->target, $world->{$who}))
            ->toThrow(AuthorizationException::class);
    }

    expect($world->target->fresh()->state)->toBe(MigrationTargetState::Locked);

    app(MigrationResolutionService::class)->markApplied($world->target, $world->admin);

    expect($world->target->fresh()->state)->toBe(MigrationTargetState::Ready);
});

test('a dba of another team cannot resolve', function () {
    $world = MigrationRunWorld::make();
    $other = MigrationRunWorld::make();
    MigrationLocks::lock($world);

    expect(fn () => app(MigrationResolutionService::class)->markApplied($world->target, $other->dba))
        ->toThrow(AuthorizationException::class);
});

test('a target that is not locked cannot be resolved', function () {
    $world = MigrationRunWorld::make();

    expect(fn () => app(MigrationResolutionService::class)->markApplied($world->target, $world->dba))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(MigrationRunService::class)->requestRetry($world->target, $world->dba))
        ->toThrow(ValidationException::class);
});

test('a target held by a retry run is not marked as applied underneath it', function () {
    $world = MigrationRunWorld::make();
    [, $step] = MigrationLocks::lock($world);

    $retry = app(MigrationRunService::class)->requestRetry($world->target, $world->dba);

    expect(fn () => app(MigrationResolutionService::class)->markApplied($world->target, $world->otherDba))
        ->toThrow(ValidationException::class);

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Partial)
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Locked)
        ->and($world->target->fresh()->active_run_id)->toBe($retry->id);
});

test('a proven applied step unlocks the target without touching the ledger', function () {
    $world = MigrationRunWorld::make();
    [, $step] = MigrationLocks::lock($world, MigrationStepStatus::Applied, reason: MigrationLockReason::Interrupted);

    expect(ledgerOf($world))->toBe([1]);

    app(MigrationResolutionService::class)->unlockProvenApplied($world->target, $world->dba);

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Applied)
        ->and($step->fresh()->resolved_by)->toBeNull()
        ->and(ledgerOf($world))->toBe([1])
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and(AuditLog::where('action', 'migration_target.unlocked')->sole()->metadata)->toMatchArray(['via' => 'proven_applied', 'step_id' => $step->id])
        ->and(AuditLog::where('action', 'migration_run.step_resolved')->count())->toBe(0);
});

test('the two unlock actions refuse a step in the other state', function () {
    $world = MigrationRunWorld::make();
    MigrationLocks::lock($world, MigrationStepStatus::Applied, reason: MigrationLockReason::Interrupted);

    expect(fn () => app(MigrationResolutionService::class)->markApplied($world->target, $world->dba))->toThrow(ValidationException::class);

    $other = MigrationRunWorld::make();
    MigrationLocks::lock($other, MigrationStepStatus::Unknown);

    expect(fn () => app(MigrationResolutionService::class)->unlockProvenApplied($other->target, $other->dba))->toThrow(ValidationException::class)
        ->and($other->target->fresh()->state)->toBe(MigrationTargetState::Locked);
});

test('a locked target takes no new run until it is resolved', function () {
    $world = MigrationRunWorld::make();
    MigrationLocks::lock($world);

    foreach (['requestApply', 'requestRollback'] as $request) {
        expect(fn () => app(MigrationRunService::class)->{$request}($world->target, $world->dba))
            ->toThrow(ValidationException::class);
    }

    expect(MigrationRun::query()->where('status', MigrationRunStatus::Pending->value)->count())->toBe(0);

    app(MigrationResolutionService::class)->markApplied($world->target, $world->dba);

    expect(app(MigrationRunService::class)->requestApply($world->target, $world->writer)->from_sequence)->toBe(2);
});

test('a retry opens an apply run that needs approval, from the failed migration to the end of the interrupted run', function () {
    $world = MigrationRunWorld::make();
    [$previous, $step] = MigrationLocks::lock($world, MigrationStepStatus::Unknown, statements: [
        1 => MigrationStatementStatus::Succeeded,
        2 => MigrationStatementStatus::Succeeded,
        3 => MigrationStatementStatus::Unknown,
    ]);

    $retry = app(MigrationRunService::class)->requestRetry($world->target, $world->dba, note: 'Lock released');
    $target = $world->target->fresh();

    expect($retry->kind)->toBe(MigrationRunKind::Apply)
        ->and($retry->status)->toBe(MigrationRunStatus::Pending)
        ->and($retry->retry_of_run_id)->toBe($previous->id)
        ->and($retry->requested_by)->toBe($world->dba->id)
        ->and([$retry->from_sequence, $retry->to_sequence])->toBe([1, 3])
        // Held by the run, still locked: nothing has been approved or started.
        ->and($target->active_run_id)->toBe($retry->id)
        ->and($target->state)->toBe(MigrationTargetState::Locked)
        ->and($retry->steps()->count())->toBe(0);

    expect(AuditLog::where('action', 'migration_run.requested')->sole()->metadata)->toMatchArray(['run_id' => $retry->id, 'retry_of_run_id' => $previous->id])
        ->and(AuditLog::where('action', 'migration_run.retried')->sole()->metadata)->toMatchArray([
            'run_id' => $retry->id,
            'retry_of_run_id' => $previous->id,
            'step_id' => $step->id,
            'previous_outcome' => 'unknown',
            'resume_ordinal' => 3,
        ]);

    // A second dba approves it like any run; the failed migration is its first step.
    app(MigrationRunApprovalService::class)->approve($retry, $world->otherDba);

    expect($retry->fresh()->status)->toBe(MigrationRunStatus::Queued)
        ->and($retry->steps()->pluck('sequence')->all())->toBe([1, 2, 3])
        ->and($world->dispatcher->dispatched)->toHaveCount(1);
});

test('a retry can end earlier than the interrupted run did', function () {
    $world = MigrationRunWorld::make();
    MigrationLocks::lock($world, MigrationStepStatus::NotApplied);

    $retry = app(MigrationRunService::class)->requestRetry($world->target, $world->dba, throughSequence: 2);

    expect([$retry->from_sequence, $retry->to_sequence])->toBe([1, 2]);
});

test('a retry that would not start at the migration that locked the target is refused', function () {
    $world = MigrationRunWorld::make();
    MigrationLocks::lock($world, MigrationStepStatus::NotApplied);
    $world->migrations[1]->forceFill(['status' => 'withdrawn'])->save();

    expect(fn () => app(MigrationRunService::class)->requestRetry($world->target, $world->dba))->toThrow(ValidationException::class);

    expect(MigrationRun::query()->where('status', MigrationRunStatus::Pending->value)->count())->toBe(0)
        ->and($world->target->fresh()->active_run_id)->toBeNull();
});

test('a retry of a rollback is a rollback of the same migration', function () {
    $world = MigrationRunWorld::make();
    MigrationLocks::applyThrough($world, 2);
    [$previous] = MigrationLocks::lock($world, MigrationStepStatus::NotApplied, MigrationRunKind::Rollback, sequence: 2);

    $retry = app(MigrationRunService::class)->requestRetry($world->target, $world->dba);

    expect($retry->kind)->toBe(MigrationRunKind::Rollback)
        ->and([$retry->from_sequence, $retry->to_sequence])->toBe([2, 2])
        ->and($retry->retry_of_run_id)->toBe($previous->id);
});

test('only one retry is open at a time, and a locked step that is already applied is unlocked, not retried', function () {
    $world = MigrationRunWorld::make();
    MigrationLocks::lock($world);

    app(MigrationRunService::class)->requestRetry($world->target, $world->dba);

    expect(fn () => app(MigrationRunService::class)->requestRetry($world->target, $world->otherDba))->toThrow(ValidationException::class);

    $other = MigrationRunWorld::make();
    MigrationLocks::lock($other, MigrationStepStatus::Applied, reason: MigrationLockReason::Interrupted);

    expect(fn () => app(MigrationRunService::class)->requestRetry($other->target, $other->dba))->toThrow(ValidationException::class);
});

test('a retry run that is rejected leaves the target locked', function () {
    $world = MigrationRunWorld::make();
    MigrationLocks::lock($world);

    $retry = app(MigrationRunService::class)->requestRetry($world->target, $world->dba);
    app(MigrationRunApprovalService::class)->reject($retry, $world->otherDba, 'Not now');

    $target = $world->target->fresh();

    expect($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->active_run_id)->toBeNull()
        ->and($target->locked_step_id)->not->toBeNull();
});

test('a retry resumes after the statements that took effect and carries them over', function () {
    $world = MigrationRunWorld::make();
    [$previous, $old] = MigrationLocks::lock($world, MigrationStepStatus::Partial, statements: [
        1 => MigrationStatementStatus::Succeeded,
        2 => MigrationStatementStatus::Succeeded,
        3 => MigrationStatementStatus::Failed,
    ]);

    $retry = app(MigrationRunService::class)->requestRetry($world->target, $world->dba);
    app(MigrationRunApprovalService::class)->approve($retry, $world->otherDba);

    $new = $retry->steps()->first();

    expect(MigrationResume::previousStep($new)?->id)->toBe($old->id)
        ->and(MigrationResume::succeededPrefix($old))->toBe(2);

    MigrationResume::carryOver($old, $new, 2);
    // A second delivery does not copy them twice.
    MigrationResume::carryOver($old, $new, 2);

    $carried = MigrationStatementExecution::query()->where('step_id', $new->id)->orderBy('ordinal')->get();

    expect($carried->pluck('ordinal')->all())->toBe([1, 2])
        ->and($carried->pluck('status.value')->unique()->all())->toBe(['succeeded'])
        ->and($carried->first()->duration_ms)->toBe(12)
        // The earlier attempt keeps its own records.
        ->and(MigrationStatementExecution::query()->where('step_id', $old->id)->count())->toBe(3);
});

test('a step that did not retry another run has nothing to resume', function () {
    $world = MigrationRunWorld::make();
    $run = $world->pendingRun();
    $step = MigrationStep::factory()->create(['run_id' => $run->id, 'migration_id' => $world->migrations[1]->id]);

    expect(MigrationResume::previousStep($step))->toBeNull();
});

/**
 * A retry, approved and waiting for its worker, of a three statement MySQL
 * migration that was left locked with the given statement records.
 *
 * @param  array<int, MigrationStatementStatus>  $statements
 * @return array{0: MigrationRunWorld, 1: MigrationRun, 2: MigrationStep}
 */
function approvedRetry(array $statements, MigrationStepStatus $outcome = MigrationStepStatus::Partial): array
{
    $world = MigrationRunWorld::make(1);
    $world->connection->forceFill(['driver' => DbDriver::Mysql])->save();

    $migration = $world->migrations[1];
    $migration->forceFill([
        'up_sql' => 'INSERT INTO t VALUES (1); INSERT INTO t VALUES (2); INSERT INTO t VALUES (3)',
        'tx_mode' => MigrationTxMode::PerStatement,
    ]);
    $migration->forceFill(['checksum' => MigrationChecksum::ofMigration($migration)])->save();

    MigrationLocks::lock($world, $outcome, toSequence: 1, statements: $statements);

    $retry = app(MigrationRunService::class)->requestRetry($world->target, $world->dba);
    app(MigrationRunApprovalService::class)->approve($retry, $world->otherDba);

    return [$world, $retry->refresh(), $retry->steps()->first()];
}

/** @return array<int, string> statement status by ordinal */
function statementsOf(MigrationStep $step): array
{
    return MigrationStatementExecution::query()->where('step_id', $step->id)->orderBy('ordinal')->get()
        ->mapWithKeys(fn (MigrationStatementExecution $statement) => [$statement->ordinal => $statement->status->value])
        ->all();
}

test('a retry that ends before sending anything keeps what is on the target, so the next retry does not run it again', function (string $how) {
    [$world, $retry, $step] = approvedRetry([
        1 => MigrationStatementStatus::Succeeded,
        2 => MigrationStatementStatus::Succeeded,
        3 => MigrationStatementStatus::Failed,
    ]);

    match ($how) {
        'stopped before it started' => app(MigrationStopService::class)->request($retry, $world->dba, MigrationStopMode::AfterStatement),
        'refused by a check' => $world->migrations[1]->forceFill(['checksum' => str_repeat('0', 64)])->save(),
        'target unreachable' => $this->partialMock(DynamicConnectionFactory::class, fn ($mock) => $mock->shouldReceive('configure')->andThrow(new RuntimeException('Connection refused'))),
    };

    app(MigrationExecutor::class)->execute($step, 'worker');

    $step->refresh();

    expect($step->status)->toBe(MigrationStepStatus::Partial)
        ->and($step->error_message)->toContain('2 statement(s) of an earlier attempt')
        ->and(statementsOf($step))->toBe([1 => 'succeeded', 2 => 'succeeded'])
        ->and($world->target->fresh()->locked_step_id)->toBe($step->id);

    app(MigrationRunService::class)->requestRetry($world->target, $world->dba);

    expect(AuditLog::where('action', 'migration_run.retried')->latest('id')->first()->metadata)->toMatchArray(['resume_ordinal' => 3, 'previous_outcome' => 'partial']);
})->with(['stopped before it started', 'refused by a check', 'target unreachable']);

test('a retry of an unknown migration that sends nothing stays unknown', function () {
    [$world, $retry, $step] = approvedRetry([1 => MigrationStatementStatus::Unknown], MigrationStepStatus::Unknown);

    $this->partialMock(DynamicConnectionFactory::class, fn ($mock) => $mock->shouldReceive('configure')->andThrow(new RuntimeException('Connection refused')));

    app(MigrationExecutor::class)->execute($step, 'worker');

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Unknown)
        ->and($world->target->fresh()->locked_reason)->toBe(MigrationLockReason::Unknown);
});

test('the carried statements are copied all together or not at all', function () {
    $world = MigrationRunWorld::make();
    [, $old] = MigrationLocks::lock($world, statements: [
        1 => MigrationStatementStatus::Succeeded,
        2 => MigrationStatementStatus::Succeeded,
        3 => MigrationStatementStatus::Succeeded,
    ]);
    $new = MigrationStep::factory()->create(['run_id' => $world->pendingRun()->id, 'migration_id' => $world->migrations[1]->id]);

    $failing = true;
    MigrationStatementExecution::creating(function (MigrationStatementExecution $statement) use (&$failing) {
        if ($failing && $statement->ordinal === 2) {
            throw new RuntimeException('the application database went away');
        }
    });

    expect(fn () => MigrationResume::carryOver($old, $new, 3))->toThrow(RuntimeException::class)
        ->and(statementsOf($new))->toBe([]);

    $failing = false;
    MigrationResume::carryOver($old, $new, 3);

    expect(MigrationResume::succeededPrefix($new))->toBe(3);
});

test('a brief application database error while the statements are carried over loses none of them', function () {
    [, , $step] = approvedRetry([
        1 => MigrationStatementStatus::Succeeded,
        2 => MigrationStatementStatus::Succeeded,
        3 => MigrationStatementStatus::Succeeded,
    ], MigrationStepStatus::Unknown);

    $failures = 1;
    MigrationStatementExecution::creating(function (MigrationStatementExecution $statement) use (&$failures) {
        if ($statement->ordinal === 2 && $failures-- > 0) {
            throw new PDOException('the application database went away');
        }
    });

    $this->partialMock(DynamicConnectionFactory::class, fn ($mock) => $mock->shouldReceive('configure')->andThrow(new RuntimeException('Connection refused')));

    app(MigrationExecutor::class)->execute($step, 'worker');

    expect(statementsOf($step->fresh()))->toBe([1 => 'succeeded', 2 => 'succeeded', 3 => 'succeeded']);
});

test('a retry that would end before the migration that locked the target is refused', function () {
    $world = MigrationRunWorld::make();
    MigrationLocks::applyThrough($world, 1);
    MigrationLocks::lock($world, MigrationStepStatus::NotApplied, sequence: 2);

    expect(fn () => app(MigrationRunService::class)->requestRetry($world->target, $world->dba, throughSequence: 1))
        ->toThrow(ValidationException::class, 'Choose the number of a pending migration');

    expect($world->target->fresh()->active_run_id)->toBeNull();
});
