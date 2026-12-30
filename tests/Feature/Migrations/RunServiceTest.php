<?php

use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationTargetState;
use App\Models\AuditLog;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Services\Migrations\MigrationLedger;
use App\Services\Migrations\MigrationRunService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Support\MigrationRunWorld;

beforeEach(fn () => Notification::fake());

/** Mark migrations 1..$through as applied on the world's target through an applied step of an apply run. */
function applyThrough(MigrationRunWorld $world, int $through): void
{
    $run = MigrationRun::factory()->create([
        'project_id' => $world->project->id,
        'connection_id' => $world->connection->id,
        'status' => MigrationRunStatus::Succeeded,
        'from_sequence' => 1,
        'to_sequence' => $through,
        'requested_by' => $world->dba->id,
    ]);

    for ($sequence = 1; $sequence <= $through; $sequence++) {
        MigrationStep::factory()->applied()->create([
            'run_id' => $run->id,
            'migration_id' => $world->migrations[$sequence]->id,
            'sequence' => $sequence,
        ]);
    }
}

test('a dba opens an apply run over every pending migration and holds the target', function () {
    $world = MigrationRunWorld::make();

    $run = app(MigrationRunService::class)->requestApply($world->target, $world->dba, note: 'Release 12');

    expect($run->kind)->toBe(MigrationRunKind::Apply)
        ->and($run->status)->toBe(MigrationRunStatus::Pending)
        ->and($run->from_sequence)->toBe(1)
        ->and($run->to_sequence)->toBe(3)
        ->and($run->requested_by)->toBe($world->dba->id)
        ->and($run->note)->toBe('Release 12')
        ->and($world->target->fresh()->active_run_id)->toBe($run->id)
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Ready);

    $log = AuditLog::where('action', 'migration_run.requested')->sole();

    expect($log->user_id)->toBe($world->dba->id)
        ->and($log->connection_id)->toBe($world->connection->id)
        ->and($log->metadata['run_id'])->toBe($run->id)
        ->and($log->metadata['kind'])->toBe('apply')
        ->and($log->metadata['to_sequence'])->toBe(3);
});

test('a developer with a write grant may request a run', function () {
    $world = MigrationRunWorld::make();

    $run = app(MigrationRunService::class)->requestApply($world->target, $world->writer);

    expect($run->requested_by)->toBe($world->writer->id);
});

test('the range starts at the first pending migration and may end earlier', function () {
    $world = MigrationRunWorld::make(5);
    applyThrough($world, 2);

    $run = app(MigrationRunService::class)->requestApply($world->target, $world->dba, throughSequence: 4);

    expect($run->from_sequence)->toBe(3)
        ->and($run->to_sequence)->toBe(4);
});

test('a number that is not pending is refused and nothing is left behind', function () {
    $world = MigrationRunWorld::make(3);
    applyThrough($world, 1);

    foreach ([1, 9] as $through) {
        expect(fn () => app(MigrationRunService::class)->requestApply($world->target, $world->dba, throughSequence: $through))
            ->toThrow(ValidationException::class);
    }

    expect(MigrationRun::where('status', MigrationRunStatus::Pending->value)->count())->toBe(0)
        ->and($world->target->fresh()->active_run_id)->toBeNull();
});

test('a developer with only a read grant cannot open a run', function () {
    $world = MigrationRunWorld::make();

    expect(fn () => app(MigrationRunService::class)->requestApply($world->target, $world->reader))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(MigrationRunService::class)->requestRollback($world->target, $world->reader))
        ->toThrow(AuthorizationException::class)
        ->and(MigrationRun::count())->toBe(0);
});

test('an auditor and a stranger cannot open a run', function () {
    $world = MigrationRunWorld::make();

    expect(fn () => app(MigrationRunService::class)->requestApply($world->target, $world->auditor))
        ->toThrow(AuthorizationException::class);
});

test('a locked target takes no new run', function () {
    $world = MigrationRunWorld::make();
    $world->target->forceFill(['state' => MigrationTargetState::Locked])->save();

    expect(fn () => app(MigrationRunService::class)->requestApply($world->target, $world->dba))
        ->toThrow(ValidationException::class)
        ->and(MigrationRun::count())->toBe(0);
});

test('a second open run on the same target is refused', function () {
    $world = MigrationRunWorld::make();
    $service = app(MigrationRunService::class);

    $first = $service->requestApply($world->target, $world->dba);

    $caught = null;

    try {
        $service->requestApply($world->target, $world->otherDba);
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->not->toBeNull()
        ->and($caught->errors())->toHaveKey('target')
        ->and(MigrationRun::count())->toBe(1)
        ->and($world->target->fresh()->active_run_id)->toBe($first->id);
});

test('nothing pending means no run', function () {
    $world = MigrationRunWorld::make(2);
    applyThrough($world, 2);

    expect(fn () => app(MigrationRunService::class)->requestApply($world->target, $world->dba))
        ->toThrow(ValidationException::class);
});

test('a withdrawn migration is not part of the range', function () {
    $world = MigrationRunWorld::make(3);
    $world->migrations[2]->forceFill(['status' => 'withdrawn', 'withdrawn_at' => now()])->save();

    $run = app(MigrationRunService::class)->requestApply($world->target, $world->dba);

    expect($run->from_sequence)->toBe(1)
        ->and($run->to_sequence)->toBe(3)
        ->and(app(MigrationLedger::class)->pending($world->target)->pluck('sequence')->all())->toBe([1, 3]);
});

test('a rollback is requested for the migration applied last', function () {
    $world = MigrationRunWorld::make(3);
    applyThrough($world, 2);

    $run = app(MigrationRunService::class)->requestRollback($world->target, $world->dba);

    expect($run->kind)->toBe(MigrationRunKind::Rollback)
        ->and($run->from_sequence)->toBe(2)
        ->and($run->to_sequence)->toBe(2)
        ->and($world->target->fresh()->active_run_id)->toBe($run->id)
        ->and(AuditLog::where('action', 'migration_run.requested')->sole()->metadata['kind'])->toBe('rollback');
});

test('a migration without a down script cannot be rolled back', function () {
    $world = MigrationRunWorld::make(2);
    applyThrough($world, 2);
    $world->migrations[2]->forceFill(['down_sql' => null])->save();

    $caught = null;

    try {
        app(MigrationRunService::class)->requestRollback($world->target, $world->dba);
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught->errors())->toHaveKey('down_sql')
        ->and(MigrationRun::where('kind', MigrationRunKind::Rollback->value)->count())->toBe(0)
        ->and($world->target->fresh()->active_run_id)->toBeNull();
});

test('nothing applied means nothing to roll back', function () {
    $world = MigrationRunWorld::make(2);

    expect(fn () => app(MigrationRunService::class)->requestRollback($world->target, $world->dba))
        ->toThrow(ValidationException::class);
});

test('a note that is too long is refused', function () {
    $world = MigrationRunWorld::make();

    expect(fn () => app(MigrationRunService::class)->requestApply($world->target, $world->dba, note: str_repeat('x', 1001)))
        ->toThrow(ValidationException::class)
        ->and(MigrationRun::count())->toBe(0);
});
