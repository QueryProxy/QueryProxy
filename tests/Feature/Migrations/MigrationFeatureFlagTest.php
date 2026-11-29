<?php

use App\Models\Connection;
use App\Models\MigrationProject;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Models\ProjectMigration;
use App\Models\Team;
use App\Support\ExecutionTimeout;
use App\Support\SqlServerReferentialActions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

test('the migration routes answer 404 until the feature is switched on', function () {
    Route::middleware('migrations.enabled')->get('/__migrations-probe', fn () => 'ok');

    config(['queryproxy.migrations.enabled' => false]);
    $this->get('/__migrations-probe')->assertNotFound();

    config(['queryproxy.migrations.enabled' => true]);
    $this->get('/__migrations-probe')->assertOk();
});

test('the feature is off by default and its limits have defaults', function () {
    expect(config('queryproxy.migrations.enabled'))->toBeFalse()
        ->and(config('queryproxy.migrations.timeout'))->toBe(3600)
        ->and(config('queryproxy.migrations.lock_timeout'))->toBe(5);
});

test('the migration timeout follows the digits-only rule with a one hour default and a 24 hour maximum', function (mixed $raw, int $expected) {
    expect(ExecutionTimeout::resolveMigration($raw))->toBe($expected);
})->with([
    'valid' => ['7200', 7200],
    'the maximum' => ['86400', 86400],
    'above the maximum' => ['90000', 86400],
    'text' => ['abc', 3600],
    'zero' => ['0', 3600],
    'decimal' => ['1.5', 3600],
    'null' => [null, 3600],
]);

test('a migration runs with its own timeout, capped by the ceiling', function (?int $own, int $expected) {
    expect(ExecutionTimeout::forMigration($own, 3600))->toBe($expected);
})->with([
    'none' => [null, 3600],
    'shorter' => [600, 600],
    'longer than the ceiling' => [7200, 3600],
    'zero' => [0, 3600],
]);

test('releaseTeamRows removes a team\'s migration projects with their steps and leaves other teams alone', function () {
    $team = Team::factory()->create();
    $other = Team::factory()->create();

    $project = MigrationProject::factory()->create(['team_id' => $team->id]);
    $target = MigrationTarget::factory()->create(['project_id' => $project->id]);
    $migration = ProjectMigration::factory()->published()->create(['project_id' => $project->id]);
    $run = MigrationRun::factory()->create(['project_id' => $project->id, 'connection_id' => $target->connection_id]);
    MigrationStep::factory()->create(['run_id' => $run->id, 'migration_id' => $migration->id]);

    $otherProject = MigrationProject::factory()->create(['team_id' => $other->id]);
    $otherTarget = MigrationTarget::factory()->create(['project_id' => $otherProject->id]);
    $otherMigration = ProjectMigration::factory()->published()->create(['project_id' => $otherProject->id]);
    $otherRun = MigrationRun::factory()->create(['project_id' => $otherProject->id, 'connection_id' => $otherTarget->connection_id]);
    MigrationStep::factory()->create(['run_id' => $otherRun->id, 'migration_id' => $otherMigration->id]);

    SqlServerReferentialActions::releaseTeamRows(DB::connection(), $team->id);

    expect(MigrationProject::find($project->id))->toBeNull()
        ->and(MigrationStep::where('run_id', $run->id)->count())->toBe(0)
        ->and(MigrationRun::find($run->id))->toBeNull()
        ->and(ProjectMigration::find($migration->id))->toBeNull()
        ->and(MigrationTarget::find($target->id))->toBeNull()
        // The team's connection is not part of what is released.
        ->and(Connection::find($target->connection_id))->not->toBeNull()
        ->and(MigrationProject::find($otherProject->id))->not->toBeNull()
        ->and(MigrationStep::where('run_id', $otherRun->id)->count())->toBe(1);
});

test('deleting a connection removes its targets and runs but keeps the project and its migrations', function () {
    $target = MigrationTarget::factory()->create();
    $migration = ProjectMigration::factory()->published()->create(['project_id' => $target->project_id]);
    $run = MigrationRun::factory()->create(['project_id' => $target->project_id, 'connection_id' => $target->connection_id]);
    MigrationStep::factory()->create(['run_id' => $run->id, 'migration_id' => $migration->id]);

    Connection::find($target->connection_id)->delete();

    expect(MigrationTarget::find($target->id))->toBeNull()
        ->and(MigrationRun::find($run->id))->toBeNull()
        ->and(MigrationStep::count())->toBe(0)
        ->and(MigrationProject::find($target->project_id))->not->toBeNull()
        ->and(ProjectMigration::find($migration->id))->not->toBeNull();
});
