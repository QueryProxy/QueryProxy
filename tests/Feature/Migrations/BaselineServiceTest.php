<?php

use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Models\AuditLog;
use App\Models\MigrationProject;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Models\ProjectMigration;
use App\Models\Team;
use App\Models\User;
use App\Services\Migrations\MigrationBaselineService;
use App\Services\Migrations\MigrationLedger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * A target of a project with published migrations 1..$count, and one user per role.
 *
 * @return array{target: MigrationTarget, migrations: array<int, ProjectMigration>, dba: User, developer: User, auditor: User}
 */
function baselineSetup(int $count = 5): array
{
    $team = Team::factory()->create();
    $users = [];

    foreach (['dba', 'developer', 'auditor'] as $role) {
        $users[$role] = User::factory()->create();
        $team->users()->attach($users[$role], ['role' => $role]);
    }

    $target = MigrationTarget::factory()->create(['project_id' => MigrationProject::factory()->create(['team_id' => $team->id])->id]);
    $migrations = [];

    for ($sequence = 1; $sequence <= $count; $sequence++) {
        $migrations[$sequence] = ProjectMigration::factory()->published($sequence)->create(['project_id' => $target->project_id]);
    }

    return ['target' => $target, 'migrations' => $migrations, ...$users];
}

test('a baseline marks the migrations up to the chosen number as applied without running anything', function () {
    ['target' => $target, 'dba' => $dba] = baselineSetup();

    $run = app(MigrationBaselineService::class)->baseline($target, 3, $dba, 'Imported from the old tool');

    expect($run->kind)->toBe(MigrationRunKind::Baseline)
        ->and($run->status)->toBe(MigrationRunStatus::Succeeded)
        ->and($run->from_sequence)->toBe(1)
        ->and($run->to_sequence)->toBe(3)
        ->and($run->requested_by)->toBe($dba->id)
        ->and($run->finished_at)->not->toBeNull();

    $steps = MigrationStep::where('run_id', $run->id)->orderBy('sequence')->get();

    expect($steps->pluck('sequence')->all())->toBe([1, 2, 3])
        ->and($steps->pluck('status')->unique()->all())->toBe([MigrationStepStatus::ResolvedApplied])
        ->and($steps->pluck('resolved_by')->unique()->all())->toBe([$dba->id])
        ->and($steps->first()->checksum)->not->toBeNull();

    $ledger = app(MigrationLedger::class);

    expect($ledger->applied($target)->pluck('sequence')->all())->toBe([1, 2, 3])
        ->and($ledger->firstPending($target)->sequence)->toBe(4);

    $target->refresh();

    expect($target->state)->toBe(MigrationTargetState::Ready)
        ->and($target->active_run_id)->toBeNull();

    $log = AuditLog::where('action', 'migration.baselined')->sole();

    expect($log->user_id)->toBe($dba->id)
        ->and($log->connection_id)->toBe($target->connection_id)
        ->and($log->metadata['through_sequence'])->toBe(3)
        ->and($log->metadata['migrations'])->toBe(3)
        ->and($log->metadata['run_id'])->toBe($run->id);
});

test('a baseline on a ledger that holds applied migrations is refused and writes nothing', function () {
    ['target' => $target, 'migrations' => $migrations, 'dba' => $dba] = baselineSetup();
    $run = MigrationRun::factory()->create([
        'project_id' => $target->project_id,
        'connection_id' => $target->connection_id,
        'kind' => MigrationRunKind::Apply,
        'status' => MigrationRunStatus::Succeeded,
    ]);
    MigrationStep::factory()->applied()->create(['run_id' => $run->id, 'migration_id' => $migrations[1]->id]);

    expect(fn () => app(MigrationBaselineService::class)->baseline($target, 3, $dba))->toThrow(ValidationException::class)
        ->and(MigrationRun::where('kind', MigrationRunKind::Baseline->value)->count())->toBe(0)
        ->and(MigrationStep::count())->toBe(1)
        ->and($target->refresh()->active_run_id)->toBeNull()
        ->and(AuditLog::where('action', 'migration.baselined')->count())->toBe(0);
});

test('a second baseline on the same target is refused', function () {
    ['target' => $target, 'dba' => $dba] = baselineSetup();
    $service = app(MigrationBaselineService::class);

    $service->baseline($target, 2, $dba);

    expect(fn () => $service->baseline($target, 4, $dba))->toThrow(ValidationException::class)
        ->and(MigrationStep::count())->toBe(2)
        ->and(MigrationRun::count())->toBe(1);
});

test('a baseline needs the number of a published migration', function (int $sequence) {
    ['target' => $target, 'dba' => $dba] = baselineSetup(3);
    ProjectMigration::factory()->create(['project_id' => $target->project_id]);
    ProjectMigration::factory()->withdrawn(4)->create(['project_id' => $target->project_id]);

    expect(fn () => app(MigrationBaselineService::class)->baseline($target, $sequence, $dba))->toThrow(ValidationException::class)
        ->and(MigrationRun::count())->toBe(0)
        ->and(MigrationStep::count())->toBe(0)
        ->and($target->refresh()->active_run_id)->toBeNull();
})->with([
    'beyond the last' => 99,
    'a withdrawn number' => 4,
    'zero' => 0,
]);

test('a baseline skips withdrawn migrations inside its range', function () {
    ['target' => $target, 'migrations' => $migrations, 'dba' => $dba] = baselineSetup(4);
    $migrations[2]->forceFill(['status' => 'withdrawn', 'withdrawn_at' => now()])->save();

    $run = app(MigrationBaselineService::class)->baseline($target, 4, $dba);

    expect(MigrationStep::where('run_id', $run->id)->orderBy('sequence')->pluck('sequence')->all())->toBe([1, 3, 4]);
});

test('a baseline needs a ready target: not one with an open run, a running one or a locked one', function (string $arrange) {
    ['target' => $target, 'dba' => $dba] = baselineSetup();

    match ($arrange) {
        'open run' => (function () use ($target) {
            $run = MigrationRun::factory()->status(MigrationRunStatus::Pending)->create(['project_id' => $target->project_id, 'connection_id' => $target->connection_id]);
            MigrationTarget::whereKey($target->id)->update(['active_run_id' => $run->id]);
        })(),
        'running' => MigrationTarget::whereKey($target->id)->update(['state' => 'running']),
        'locked' => MigrationTarget::whereKey($target->id)->update(['state' => 'locked', 'locked_reason' => 'failed']),
    };

    expect(fn () => app(MigrationBaselineService::class)->baseline($target->refresh(), 3, $dba))->toThrow(ValidationException::class)
        ->and(MigrationRun::where('kind', MigrationRunKind::Baseline->value)->count())->toBe(0)
        ->and(MigrationStep::count())->toBe(0);
})->with(['open run', 'running', 'locked']);

test('only a dba baselines: a developer, an auditor and a stranger are refused', function () {
    ['target' => $target, 'developer' => $developer, 'auditor' => $auditor] = baselineSetup();
    $service = app(MigrationBaselineService::class);

    foreach ([$developer, $auditor, User::factory()->create()] as $user) {
        expect(fn () => $service->baseline($target, 3, $user))->toThrow(AuthorizationException::class);
    }

    expect(MigrationRun::count())->toBe(0);
});

test('a system admin can baseline', function () {
    ['target' => $target] = baselineSetup();
    $admin = User::factory()->create(['is_admin' => true]);

    expect(app(MigrationBaselineService::class)->baseline($target, 1, $admin)->kind)->toBe(MigrationRunKind::Baseline);
});
