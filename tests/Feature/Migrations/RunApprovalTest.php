<?php

use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationTargetState;
use App\Models\AuditLog;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\ProjectMigration;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Migrations\Contracts\DispatchesMigrationSteps;
use App\Services\Migrations\MigrationRunService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Support\MigrationRunWorld;

beforeEach(fn () => Notification::fake());

/** An apply run opened the real way, so the target is claimed by it. */
function openedRun(MigrationRunWorld $world, ?int $through = null)
{
    return app(MigrationRunService::class)->requestApply($world->target, $world->writer, $through);
}

test('an approval writes the steps of the range and dispatches the first one once', function () {
    $world = MigrationRunWorld::make(4);
    $run = openedRun($world, 3);

    app(MigrationRunApprovalService::class)->approve($run, $world->dba);

    $steps = MigrationStep::where('run_id', $run->id)->orderBy('sequence')->get();

    expect($steps->pluck('sequence')->all())->toBe([1, 2, 3])
        ->and($steps->pluck('migration_id')->all())->toBe([$world->migrations[1]->id, $world->migrations[2]->id, $world->migrations[3]->id])
        ->and($steps->pluck('status.value')->unique()->all())->toBe(['pending'])
        ->and($steps->first()->checksum)->toBe($world->migrations[1]->checksum)
        ->and($steps->first()->tx_mode)->toBe($world->migrations[1]->tx_mode)
        ->and($world->dispatcher->dispatched)->toBe([$steps->first()->id]);

    $run->refresh();

    expect($run->status)->toBe(MigrationRunStatus::Queued)
        ->and($run->reviewed_by)->toBe($world->dba->id)
        ->and($run->review_channel)->toBe('web')
        ->and($run->reviewed_at)->not->toBeNull()
        // The target stays claimed until the run starts; the executor moves it on.
        ->and($world->target->fresh()->active_run_id)->toBe($run->id);

    $log = AuditLog::where('action', 'migration_run.approved')->sole();

    expect($log->metadata['override'])->toBeFalse()
        ->and($log->metadata['steps'])->toBe(3)
        ->and($log->metadata)->not->toHaveKey('reason');
});

test('a rollback approval makes a single step for the migration taken back', function () {
    $world = MigrationRunWorld::make(2);
    $applied = MigrationRun::factory()->create([
        'project_id' => $world->project->id,
        'connection_id' => $world->connection->id,
        'status' => MigrationRunStatus::Succeeded,
        'from_sequence' => 1,
        'to_sequence' => 2,
        'requested_by' => $world->dba->id,
    ]);
    foreach ([1, 2] as $sequence) {
        MigrationStep::factory()->applied()->create(['run_id' => $applied->id, 'migration_id' => $world->migrations[$sequence]->id, 'sequence' => $sequence]);
    }

    $run = app(MigrationRunService::class)->requestRollback($world->target, $world->dba);

    app(MigrationRunApprovalService::class)->approve($run, $world->otherDba);

    $step = MigrationStep::where('run_id', $run->id)->sole();

    expect($run->refresh()->kind)->toBe(MigrationRunKind::Rollback)
        ->and($step->sequence)->toBe(2)
        ->and($step->migration_id)->toBe($world->migrations[2]->id)
        ->and($world->dispatcher->dispatched)->toBe([$step->id]);
});

test('the requester cannot approve their own run', function () {
    $world = MigrationRunWorld::make();
    $run = openedRun($world);

    expect(fn () => app(MigrationRunApprovalService::class)->approve($run, $world->writer))
        ->toThrow(AuthorizationException::class)
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Pending)
        ->and($world->dispatcher->dispatched)->toBe([]);
});

test('a dba requesting their own run cannot approve it either, but an admin can as an override', function () {
    $world = MigrationRunWorld::make();
    $run = app(MigrationRunService::class)->requestApply($world->target, $world->dba);

    expect(fn () => app(MigrationRunApprovalService::class)->approve($run, $world->dba))
        ->toThrow(AuthorizationException::class);

    app(MigrationRunApprovalService::class)->approve($run, $world->admin, 'web', '  Production freeze lifted, signed off by the CTO  ');

    $log = AuditLog::where('action', 'migration_run.approved')->sole();

    expect($log->metadata['override'])->toBeTrue()
        ->and($log->metadata['reason'])->toBe('Production freeze lifted, signed off by the CTO')
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Queued);
});

test('an admin override without a reason is refused and nothing changes', function () {
    $world = MigrationRunWorld::make();
    $run = openedRun($world);

    foreach ([null, '', "  \n "] as $reason) {
        $caught = null;

        try {
            app(MigrationRunApprovalService::class)->approve($run, $world->admin, 'web', $reason);
        } catch (ValidationException $e) {
            $caught = $e;
        }

        expect($caught)->not->toBeNull()
            ->and($caught->errors())->toHaveKey('reason');
    }

    expect(fn () => app(MigrationRunApprovalService::class)->approve($run, $world->admin, 'web', str_repeat('x', 1001)))
        ->toThrow(ValidationException::class);

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Pending)
        ->and(MigrationStep::count())->toBe(0)
        ->and($world->dispatcher->dispatched)->toBe([])
        ->and(AuditLog::where('action', 'migration_run.approved')->count())->toBe(0);
});

test('a dba who is not the requester approves without a reason and it is not an override', function () {
    $world = MigrationRunWorld::make();
    $run = openedRun($world);

    app(MigrationRunApprovalService::class)->approve($run, $world->otherDba, 'slack');

    expect(AuditLog::where('action', 'migration_run.approved')->sole()->metadata['channel'])->toBe('slack')
        ->and($run->fresh()->review_channel)->toBe('slack');
});

test('a developer, an auditor and a stranger cannot decide', function () {
    $world = MigrationRunWorld::make();
    $run = openedRun($world);
    $service = app(MigrationRunApprovalService::class);

    foreach ([$world->reader, $world->auditor] as $user) {
        expect(fn () => $service->approve($run, $user))->toThrow(AuthorizationException::class)
            ->and(fn () => $service->reject($run, $user, 'no'))->toThrow(AuthorizationException::class);
    }

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Pending);
});

test('of two decisions on the same run only the first lands', function () {
    $world = MigrationRunWorld::make();
    $run = openedRun($world);
    $stale = MigrationRun::find($run->id);
    $service = app(MigrationRunApprovalService::class);

    $service->approve($run, $world->dba);

    // A second reviewer still holds a copy that says pending.
    expect(fn () => $service->approve($stale, $world->otherDba))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->reject(MigrationRun::find($run->id)->forceFill(['status' => MigrationRunStatus::Pending]), $world->otherDba, 'late'))
        ->toThrow(AuthorizationException::class);

    expect(MigrationStep::where('run_id', $run->id)->count())->toBe(3)
        ->and($world->dispatcher->dispatched)->toHaveCount(1)
        ->and(AuditLog::where('action', 'migration_run.approved')->count())->toBe(1)
        ->and(AuditLog::where('action', 'migration_run.rejected')->count())->toBe(0)
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Queued);
});

test('a rejection records the reason and releases the target for a new run', function () {
    $world = MigrationRunWorld::make();
    $run = openedRun($world);

    app(MigrationRunApprovalService::class)->reject($run, $world->dba, 'Wrong window', 'teams');

    $run->refresh();

    expect($run->status)->toBe(MigrationRunStatus::Rejected)
        ->and($run->rejection_reason)->toBe('Wrong window')
        ->and($run->review_channel)->toBe('teams')
        ->and($run->reviewed_by)->toBe($world->dba->id)
        ->and($run->finished_at)->not->toBeNull()
        ->and($world->target->fresh()->active_run_id)->toBeNull()
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and(MigrationStep::count())->toBe(0)
        ->and($world->dispatcher->dispatched)->toBe([]);

    $log = AuditLog::where('action', 'migration_run.rejected')->sole();

    expect($log->metadata['reason'])->toBe('Wrong window');

    // The pair is free again.
    expect(app(MigrationRunService::class)->requestApply($world->target, $world->dba)->status)->toBe(MigrationRunStatus::Pending);
});

test('the requester cancels a pending run, nobody else does, and a decided run stays', function () {
    $world = MigrationRunWorld::make();
    $run = openedRun($world);
    $service = app(MigrationRunApprovalService::class);

    expect(fn () => $service->cancel($run, $world->otherDba))->toThrow(AuthorizationException::class);

    $service->cancel($run, $world->writer);

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Cancelled)
        ->and($world->target->fresh()->active_run_id)->toBeNull()
        ->and(AuditLog::where('action', 'migration_run.cancelled')->sole()->user_id)->toBe($world->writer->id);

    expect(fn () => $service->cancel($run->fresh(), $world->writer))->toThrow(AuthorizationException::class);

    $second = openedRun($world);
    $service->approve($second, $world->dba);

    expect(fn () => $service->cancel(MigrationRun::find($second->id)->forceFill(['status' => MigrationRunStatus::Pending]), $world->writer))
        ->toThrow(AuthorizationException::class)
        ->and($second->fresh()->status)->toBe(MigrationRunStatus::Queued);
});

test('a migration that is no longer published stops the approval and the run stays pending', function () {
    $world = MigrationRunWorld::make(2);
    $run = openedRun($world);

    ProjectMigration::whereKey($world->migrations[2]->id)->update(['status' => 'withdrawn']);

    $caught = null;

    try {
        app(MigrationRunApprovalService::class)->approve($run, $world->dba);
    } catch (ValidationException $e) {
        $caught = $e;
    }

    // The caller's own copy shows what the database holds, not the claim that was undone.
    expect($caught)->not->toBeNull()
        ->and($run->status)->toBe(MigrationRunStatus::Pending)
        ->and($run->reviewed_by)->toBeNull();

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Pending)
        ->and($run->fresh()->reviewed_by)->toBeNull()
        ->and(MigrationStep::count())->toBe(0)
        ->and($world->dispatcher->dispatched)->toBe([]);
});

test('an approval whose dispatch fails is undone', function () {
    $world = MigrationRunWorld::make();
    $run = openedRun($world);

    app()->instance(DispatchesMigrationSteps::class, new class implements DispatchesMigrationSteps
    {
        public function dispatchStep(MigrationStep $step): void
        {
            throw new RuntimeException('queue down');
        }
    });

    expect(fn () => app(MigrationRunApprovalService::class)->approve($run, $world->dba))
        ->toThrow(RuntimeException::class);

    expect($run->status)->toBe(MigrationRunStatus::Pending)
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Pending)
        ->and(MigrationStep::count())->toBe(0)
        ->and(AuditLog::where('action', 'migration_run.approved')->count())->toBe(0);
});
