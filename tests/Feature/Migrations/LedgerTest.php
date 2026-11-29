<?php

use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Models\MigrationProject;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Models\ProjectMigration;
use App\Services\Migrations\MigrationLedger;

/**
 * A project with published migrations 1..$count and a target on it.
 *
 * @return array{0: MigrationTarget, 1: array<int, ProjectMigration>}
 */
function targetWithMigrations(int $count = 5): array
{
    $target = MigrationTarget::factory()->create();
    $migrations = [];

    for ($sequence = 1; $sequence <= $count; $sequence++) {
        $migrations[$sequence] = ProjectMigration::factory()->published($sequence)->create(['project_id' => $target->project_id]);
    }

    return [$target, $migrations];
}

/** A step of the given migration in a run of the target's pair. */
function stepFor(MigrationTarget $target, ProjectMigration $migration, MigrationStepStatus $status, MigrationRunKind $kind = MigrationRunKind::Apply, array $attributes = []): MigrationStep
{
    $run = MigrationRun::factory()->create([
        'project_id' => $target->project_id,
        'connection_id' => $target->connection_id,
        'kind' => $kind,
        'status' => MigrationRunStatus::Succeeded,
        'from_sequence' => $migration->sequence,
        'to_sequence' => $migration->sequence,
    ]);

    return MigrationStep::factory()->create([
        'run_id' => $run->id,
        'migration_id' => $migration->id,
        'sequence' => $migration->sequence,
        'status' => $status,
        ...$attributes,
    ]);
}

test('the ledger splits the published migrations into applied and pending by sequence', function () {
    [$target, $migrations] = targetWithMigrations();

    foreach ([1, 2, 3] as $sequence) {
        stepFor($target, $migrations[$sequence], MigrationStepStatus::Applied);
    }

    $ledger = app(MigrationLedger::class);

    expect($ledger->applied($target)->pluck('sequence')->all())->toBe([1, 2, 3])
        ->and($ledger->pending($target)->pluck('sequence')->all())->toBe([4, 5])
        ->and($ledger->firstPending($target)->sequence)->toBe(4)
        ->and($ledger->lastApplied($target)->sequence)->toBe(3)
        ->and($ledger->isEmpty($target))->toBeFalse();
});

test('a pending range can be cut at a sequence number', function () {
    [$target] = targetWithMigrations();

    expect(app(MigrationLedger::class)->pending($target, 3)->pluck('sequence')->all())->toBe([1, 2, 3]);
});

test('a step that did not complete is not in the ledger, and its migration stays pending', function (MigrationStepStatus $status) {
    [$target, $migrations] = targetWithMigrations(3);
    stepFor($target, $migrations[1], MigrationStepStatus::Applied);
    stepFor($target, $migrations[2], $status);

    $ledger = app(MigrationLedger::class);

    expect($ledger->applied($target)->pluck('sequence')->all())->toBe([1])
        ->and($ledger->pending($target)->pluck('sequence')->all())->toBe([2, 3]);
})->with([
    MigrationStepStatus::Pending,
    MigrationStepStatus::Running,
    MigrationStepStatus::Committing,
    MigrationStepStatus::NotApplied,
    MigrationStepStatus::Partial,
    MigrationStepStatus::Unknown,
]);

test('a migration a dba resolved by hand is in the ledger', function () {
    [$target, $migrations] = targetWithMigrations(2);
    stepFor($target, $migrations[1], MigrationStepStatus::ResolvedApplied);

    $ledger = app(MigrationLedger::class);

    expect($ledger->applied($target)->pluck('sequence')->all())->toBe([1])
        ->and($ledger->firstPending($target)->sequence)->toBe(2);
});

test('a rolled back migration is pending again, and applying it again puts it back', function () {
    [$target, $migrations] = targetWithMigrations(3);
    foreach ([1, 2, 3] as $sequence) {
        stepFor($target, $migrations[$sequence], MigrationStepStatus::Applied, attributes: $sequence === 3 ? ['rolled_back_at' => now()] : []);
    }
    // The rollback run's own step is the `down` script, never a ledger entry.
    stepFor($target, $migrations[3], MigrationStepStatus::Applied, MigrationRunKind::Rollback);

    $ledger = app(MigrationLedger::class);

    expect($ledger->applied($target)->pluck('sequence')->all())->toBe([1, 2])
        ->and($ledger->lastApplied($target)->sequence)->toBe(2)
        ->and($ledger->pending($target)->pluck('sequence')->all())->toBe([3]);

    stepFor($target, $migrations[3], MigrationStepStatus::Applied);

    expect($ledger->applied($target)->pluck('sequence')->all())->toBe([1, 2, 3])
        ->and($ledger->pending($target))->toBeEmpty();
});

test('a baseline puts migrations in the ledger without a run that executed them', function () {
    [$target, $migrations] = targetWithMigrations(4);
    foreach ([1, 2, 3] as $sequence) {
        stepFor($target, $migrations[$sequence], MigrationStepStatus::ResolvedApplied, MigrationRunKind::Baseline);
    }

    $ledger = app(MigrationLedger::class);

    expect($ledger->applied($target)->pluck('sequence')->all())->toBe([1, 2, 3])
        ->and($ledger->firstPending($target)->sequence)->toBe(4);
});

test('an empty ledger is empty', function () {
    [$target] = targetWithMigrations(2);

    $ledger = app(MigrationLedger::class);

    expect($ledger->isEmpty($target))->toBeTrue()
        ->and($ledger->lastApplied($target))->toBeNull()
        ->and($ledger->firstPending($target)->sequence)->toBe(1);
});

test('drafts and withdrawn migrations are never pending', function () {
    [$target] = targetWithMigrations(1);
    ProjectMigration::factory()->create(['project_id' => $target->project_id]);
    ProjectMigration::factory()->withdrawn(2)->create(['project_id' => $target->project_id]);

    expect(app(MigrationLedger::class)->pending($target)->pluck('sequence')->all())->toBe([1]);
});

test('every pair has its own ledger', function () {
    [$target, $migrations] = targetWithMigrations(2);
    stepFor($target, $migrations[1], MigrationStepStatus::Applied);

    // Same project, another connection.
    $sibling = MigrationTarget::factory()->create(['project_id' => $target->project_id]);
    // Another project with its own migration.
    [$otherTarget, $otherMigrations] = targetWithMigrations(1);
    stepFor($otherTarget, $otherMigrations[1], MigrationStepStatus::Applied);

    $ledger = app(MigrationLedger::class);

    expect($ledger->applied($sibling))->toBeEmpty()
        ->and($ledger->pending($sibling)->pluck('sequence')->all())->toBe([1, 2])
        ->and($ledger->applied($target)->pluck('sequence')->all())->toBe([1])
        ->and($ledger->pending($otherTarget))->toBeEmpty()
        ->and(MigrationProject::count())->toBe(2);
});
