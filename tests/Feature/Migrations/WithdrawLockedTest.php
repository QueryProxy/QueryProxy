<?php

use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Enums\ProjectMigrationStatus;
use App\Models\AuditLog;
use App\Models\Connection;
use App\Models\MigrationRun;
use App\Models\MigrationTarget;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Migrations\MigrationAuthoringService;
use App\Services\Migrations\MigrationExecutor;
use App\Services\Migrations\MigrationRunService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Support\MigrationLocks;
use Tests\Support\MigrationRunWorld;

/*
 * Withdrawing a migration that was not applied and left targets locked
 * (ADR-031): a dba takes it back and the locks go with it, all or none.
 */

beforeEach(fn () => Notification::fake());

/** Another target of the same project, locked on the first migration like MigrationLocks::lock() leaves it. */
function secondLockedTarget(MigrationRunWorld $world, MigrationStepStatus $outcome): MigrationTarget
{
    $first = [$world->target, $world->connection];

    $world->connection = Connection::factory()->create(['team_id' => $world->team->id]);
    $world->target = MigrationTarget::factory()->create(['project_id' => $world->project->id, 'connection_id' => $world->connection->id]);
    MigrationLocks::lock($world, $outcome);

    $second = $world->target;
    [$world->target, $world->connection] = $first;

    return $second;
}

/** Everything a withdrawal may write. */
function writtenState(): array
{
    $rows = fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();

    return [
        'targets' => $rows('migration_targets'),
        'migrations' => $rows('project_migrations'),
        'steps' => $rows('migration_steps'),
        'runs' => $rows('migration_runs'),
        'audit' => AuditLog::count(),
    ];
}

function withdrawRefused(MigrationRunWorld $world, string $message, ?string $as = null): void
{
    $before = writtenState();

    expect(fn () => app(MigrationAuthoringService::class)->withdraw($world->migrations[1], $world->{$as ?? 'dba'}))
        ->toThrow(ValidationException::class, $message)
        ->and(writtenState())->toEqual($before);
}

test('a dba withdraws the migration that was not applied, the lock goes and the next one can be applied', function (string $who) {
    $world = MigrationRunWorld::make();
    [$run, $step] = MigrationLocks::lock($world, MigrationStepStatus::NotApplied);

    $withdrawn = app(MigrationAuthoringService::class)->withdraw($world->migrations[1], $world->{$who});

    $target = $world->target->fresh();

    expect($withdrawn->status)->toBe(ProjectMigrationStatus::Withdrawn)
        ->and($target->state)->toBe(MigrationTargetState::Ready)
        ->and($target->locked_step_id)->toBeNull()
        ->and($target->locked_reason)->toBeNull()
        ->and($target->locked_at)->toBeNull()
        // What happened stays on record.
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied)
        ->and(AuditLog::where('action', 'migration_target.unlocked')->sole()->metadata)->toMatchArray(['via' => 'withdrawn', 'step_id' => $step->id, 'run_id' => $run->id])
        ->and(AuditLog::where('action', 'migration.withdrawn')->sole()->user_id)->toBe($world->{$who}->id);

    $next = app(MigrationRunService::class)->requestApply($world->target, $world->writer);

    expect([$next->from_sequence, $next->to_sequence])->toBe([2, 3]);
})->with(['dba', 'admin']);

test('an interrupted or stopped migration that was not applied is withdrawn the same way', function (MigrationLockReason $reason) {
    $world = MigrationRunWorld::make();
    MigrationLocks::lock($world, MigrationStepStatus::NotApplied, reason: $reason);

    app(MigrationAuthoringService::class)->withdraw($world->migrations[1], $world->dba);

    expect($world->target->fresh()->state)->toBe(MigrationTargetState::Ready);
})->with([MigrationLockReason::Interrupted, MigrationLockReason::Cancelled]);

test('every target locked by it is unlocked when none applied anything', function () {
    $world = MigrationRunWorld::make();
    MigrationLocks::lock($world, MigrationStepStatus::NotApplied);
    $second = secondLockedTarget($world, MigrationStepStatus::NotApplied);

    app(MigrationAuthoringService::class)->withdraw($world->migrations[1], $world->dba);

    expect($world->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and($second->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and(AuditLog::where('action', 'migration_target.unlocked')->count())->toBe(2)
        ->and(AuditLog::where('action', 'migration.withdrawn')->count())->toBe(1);
});

test('one locked target that may hold some of it refuses the whole withdrawal', function (MigrationStepStatus $outcome) {
    $world = MigrationRunWorld::make();
    MigrationLocks::lock($world, MigrationStepStatus::NotApplied);
    secondLockedTarget($world, $outcome);

    withdrawRefused($world, 'applied to a target, or may have been');
})->with([MigrationStepStatus::Partial, MigrationStepStatus::Unknown, MigrationStepStatus::Applied]);

test('a lock that is not on a migration proven unapplied refuses the withdrawal', function (MigrationStepStatus $outcome) {
    $world = MigrationRunWorld::make();
    MigrationLocks::lock($world, $outcome);

    withdrawRefused($world, 'applied to a target, or may have been');
})->with([MigrationStepStatus::Partial, MigrationStepStatus::Unknown, MigrationStepStatus::Applied]);

test('an earlier attempt left in doubt refuses it, whatever the last one says', function (MigrationStepStatus $earlier) {
    $world = MigrationRunWorld::make();
    MigrationLocks::lock($world, $earlier);
    MigrationLocks::lock($world, MigrationStepStatus::NotApplied);

    withdrawRefused($world, 'applied to a target, or may have been');
})->with([MigrationStepStatus::Partial, MigrationStepStatus::Unknown]);

test('a migration another target has cannot be withdrawn to free a locked one', function (MigrationStepStatus $status) {
    $world = MigrationRunWorld::make();
    secondLockedTarget($world, $status);
    MigrationLocks::lock($world, MigrationStepStatus::NotApplied);

    withdrawRefused($world, 'applied to a target, or may have been');
})->with([MigrationStepStatus::Applied, MigrationStepStatus::ResolvedApplied]);

test('a rollback that did not happen leaves the migration applied', function () {
    $world = MigrationRunWorld::make();
    MigrationLocks::applyThrough($world, 1);
    MigrationLocks::lock($world, MigrationStepStatus::NotApplied, MigrationRunKind::Rollback);

    withdrawRefused($world, 'applied to a target, or may have been');
});

test('an open retry run refuses the withdrawal, and after a withdrawal there is nothing to retry', function () {
    $world = MigrationRunWorld::make();
    MigrationLocks::lock($world, MigrationStepStatus::NotApplied);
    app(MigrationRunService::class)->requestRetry($world->target, $world->dba);

    withdrawRefused($world, 'An open run covers this migration');

    $other = MigrationRunWorld::make();
    MigrationLocks::lock($other, MigrationStepStatus::NotApplied);
    app(MigrationAuthoringService::class)->withdraw($other->migrations[1], $other->dba);

    expect(fn () => app(MigrationRunService::class)->requestRetry($other->target, $other->dba))->toThrow(ValidationException::class)
        ->and($other->target->fresh()->active_run_id)->toBeNull();
});

test('only a dba lifts a lock by withdrawing', function () {
    $world = MigrationRunWorld::make();
    MigrationLocks::lock($world, MigrationStepStatus::NotApplied);

    withdrawRefused($world, 'A locked target waits on this migration; resolve the lock first.', as: 'writer');

    expect(fn () => app(MigrationAuthoringService::class)->withdraw($world->migrations[1], $world->auditor))
        ->toThrow(AuthorizationException::class)
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Locked);
});

test('a lock the dba was not told about is not lifted', function () {
    $world = MigrationRunWorld::make();
    MigrationLocks::lock($world, MigrationStepStatus::NotApplied);
    $before = writtenState();

    expect(fn () => app(MigrationAuthoringService::class)->withdraw($world->migrations[1], $world->dba, []))
        ->toThrow(ValidationException::class, 'changed')
        ->and(writtenState())->toEqual($before);

    app(MigrationAuthoringService::class)->withdraw($world->migrations[1], $world->dba, [$world->target->id]);

    expect($world->target->fresh()->state)->toBe(MigrationTargetState::Ready);
});

test('the screens are told which locks a withdrawal would lift', function () {
    $world = MigrationRunWorld::make();
    MigrationLocks::lock($world, MigrationStepStatus::NotApplied);
    $second = secondLockedTarget($world, MigrationStepStatus::NotApplied);
    $authoring = app(MigrationAuthoringService::class);
    $migration = $world->migrations[1];

    expect($authoring->unlockedByWithdrawal($migration, $world->dba)->modelKeys())->toBe([$world->target->id, $second->id])
        ->and($authoring->unlockedByWithdrawal($migration, $world->writer))->toBeEmpty()
        ->and($authoring->unlockedByWithdrawal($world->migrations[2], $world->dba))->toBeEmpty();

    $second->lockedStep->forceFill(['status' => MigrationStepStatus::Unknown])->save();

    expect($authoring->unlockedByWithdrawal($migration, $world->dba))->toBeEmpty();
});

/** An approved apply run whose first migration the real executor refuses before anything is sent. */
function failedAtFirstPending(MigrationRunWorld $world, int $faulty): MigrationRun
{
    // Changed since it was "published": refused by the checks, which need no target.
    $world->migrations[$faulty]->forceFill(['checksum' => str_repeat('0', 64)])->save();

    $run = app(MigrationRunService::class)->requestApply($world->target, $world->writer);
    app(MigrationRunApprovalService::class)->approve($run, $world->dba);
    app(MigrationExecutor::class)->execute($run->steps()->first(), 'worker');

    return $run->refresh();
}

/** @return array<int, string> step status by sequence */
function stepStatuses(MigrationRun $run): array
{
    return $run->steps()->get()->mapWithKeys(fn ($step) => [$step->sequence => $step->status->value])->all();
}

test('steps a failed run never started do not keep a later faulty migration from being withdrawn', function () {
    $world = MigrationRunWorld::make(3);
    $authoring = app(MigrationAuthoringService::class);

    $first = failedAtFirstPending($world, 1);

    expect(stepStatuses($first))->toBe([1 => 'not_applied', 2 => 'pending', 3 => 'pending']);

    $authoring->withdraw($world->migrations[1], $world->dba);

    $second = failedAtFirstPending($world, 2);

    expect(stepStatuses($second))->toBe([2 => 'not_applied', 3 => 'pending'])
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Locked)
        ->and($authoring->unlockedByWithdrawal($world->migrations[2], $world->dba)->modelKeys())->toBe([$world->target->id]);

    $authoring->withdraw($world->migrations[2], $world->dba);

    expect($world->target->fresh()->state)->toBe(MigrationTargetState::Ready);

    // #3 was never sent either: it goes too, although two runs hold a pending step of it.
    $authoring->withdraw($world->migrations[3], $world->dba);

    expect($world->migrations[3]->fresh()->status)->toBe(ProjectMigrationStatus::Withdrawn);
});

test('a step that waits in an open run still keeps its migration', function () {
    $world = MigrationRunWorld::make(2);
    $run = app(MigrationRunService::class)->requestApply($world->target, $world->writer);
    app(MigrationRunApprovalService::class)->approve($run, $world->dba);
    $before = writtenState();

    expect(stepStatuses($run))->toBe([1 => 'pending', 2 => 'pending'])
        ->and(fn () => app(MigrationAuthoringService::class)->withdraw($world->migrations[2], $world->dba))
        ->toThrow(ValidationException::class, 'An open run covers this migration')
        ->and(writtenState())->toEqual($before);
});

/*
 * A later migration of an interrupted run can be withdrawn while the target is
 * locked: a retry then ends at the last one of that run that is still pending.
 */

test('a retry without a chosen end stops before what was withdrawn from the interrupted run', function (array $withdrawn, int $end) {
    $world = MigrationRunWorld::make(4);
    MigrationLocks::lock($world, MigrationStepStatus::Partial, toSequence: 3);

    foreach ($withdrawn as $sequence) {
        app(MigrationAuthoringService::class)->withdraw($world->migrations[$sequence], $world->writer);
    }

    $run = app(MigrationRunService::class)->requestRetry($world->target, $world->dba);
    app(MigrationRunApprovalService::class)->approve($run, $world->otherDba);

    // #4 was never part of that run and is not swept in.
    expect([$run->from_sequence, $run->to_sequence])->toBe([1, $end])
        ->and(array_keys(stepStatuses($run)))->toBe(array_values(array_diff(range(1, $end), $withdrawn)));
})->with([
    'the last one' => [[3], 2],
    'one in the middle' => [[2], 3],
    'all that was left' => [[2, 3], 1],
]);

test('a withdrawn migration that is chosen as the end of a retry is still refused', function () {
    $world = MigrationRunWorld::make(3);
    MigrationLocks::lock($world, MigrationStepStatus::Partial);
    app(MigrationAuthoringService::class)->withdraw($world->migrations[3], $world->writer);

    expect(fn () => app(MigrationRunService::class)->requestRetry($world->target, $world->dba, 3))
        ->toThrow(ValidationException::class, 'Choose the number of a pending migration')
        ->and($world->target->fresh()->active_run_id)->toBeNull();
});

test('when the whole interrupted run is withdrawn there is no lock and nothing to retry', function () {
    $world = MigrationRunWorld::make(3);
    MigrationLocks::lock($world, MigrationStepStatus::NotApplied);

    foreach ([3, 2] as $sequence) {
        app(MigrationAuthoringService::class)->withdraw($world->migrations[$sequence], $world->writer);
    }

    app(MigrationAuthoringService::class)->withdraw($world->migrations[1], $world->dba);

    expect($world->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and(fn () => app(MigrationRunService::class)->requestRetry($world->target, $world->dba))
        ->toThrow(ValidationException::class, 'Only a locked target')
        ->and(fn () => app(MigrationRunService::class)->requestApply($world->target, $world->writer))
        ->toThrow(ValidationException::class, 'Nothing is pending');
});
