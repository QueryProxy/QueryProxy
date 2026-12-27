<?php

use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Models\AuditLog;
use App\Models\Connection;
use App\Models\MigrationProject;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Models\ProjectMigration;
use App\Models\Team;
use App\Models\User;
use App\Services\Migrations\MigrationEngineProbe;
use App\Services\Migrations\MigrationProjectService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

// The connections of these tests point at no server; what one answers is set where it matters.
beforeEach(fn () => $this->partialMock(MigrationEngineProbe::class, fn ($mock) => $mock->shouldReceive('version')->andReturn('PostgreSQL 17.6 on x86_64-pc-linux-gnu')));

/**
 * A team with one user per role.
 *
 * @return array{team: Team, dba: User, developer: User, auditor: User}
 */
function projectServiceTeam(): array
{
    $team = Team::factory()->create();
    $users = [];

    foreach (['dba', 'developer', 'auditor'] as $role) {
        $users[$role] = User::factory()->create();
        $team->users()->attach($users[$role], ['role' => $role]);
    }

    return ['team' => $team, ...$users];
}

test('a dba creates a project and the creation is audited', function () {
    ['team' => $team, 'dba' => $dba] = projectServiceTeam();

    $project = app(MigrationProjectService::class)->create($team, $dba, '  Billing schema ', 'Invoices');

    expect($project->team_id)->toBe($team->id)
        ->and($project->name)->toBe('Billing schema')
        ->and($project->created_by)->toBe($dba->id)
        ->and($project->last_sequence)->toBe(0);

    $log = AuditLog::where('action', 'migration_project.created')->sole();

    expect($log->user_id)->toBe($dba->id)
        ->and($log->team_id)->toBe($team->id)
        ->and($log->metadata['project_id'])->toBe($project->id);
});

test('a developer, an auditor and a stranger cannot create a project; a system admin can', function () {
    ['team' => $team, 'developer' => $developer, 'auditor' => $auditor] = projectServiceTeam();
    $stranger = User::factory()->create();
    $admin = User::factory()->create(['is_admin' => true]);
    $service = app(MigrationProjectService::class);

    foreach ([$developer, $auditor, $stranger] as $user) {
        expect(fn () => $service->create($team, $user, 'Nope'))->toThrow(AuthorizationException::class);
    }

    expect(MigrationProject::count())->toBe(0)
        ->and($service->create($team, $admin, 'By admin')->name)->toBe('By admin');
});

test('a project name is required and unique within the team', function () {
    ['team' => $team, 'dba' => $dba] = projectServiceTeam();
    $service = app(MigrationProjectService::class);

    $service->create($team, $dba, 'Billing');

    expect(fn () => $service->create($team, $dba, 'Billing'))->toThrow(ValidationException::class)
        ->and(fn () => $service->create($team, $dba, '   '))->toThrow(ValidationException::class);

    // Another team may use the same name.
    $other = Team::factory()->create();
    $otherDba = User::factory()->create();
    $other->users()->attach($otherDba, ['role' => 'dba']);

    expect($service->create($other, $otherDba, 'Billing')->team_id)->toBe($other->id);
});

test('a dba renames a project but not into a name that is taken', function () {
    ['team' => $team, 'dba' => $dba, 'developer' => $developer] = projectServiceTeam();
    $service = app(MigrationProjectService::class);

    $first = $service->create($team, $dba, 'First');
    $service->create($team, $dba, 'Second');

    expect(fn () => $service->update($first, $developer, 'Renamed'))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->update($first, $dba, 'Second'))->toThrow(ValidationException::class);

    $service->update($first, $dba, 'First renamed', 'Now with a description');

    expect($first->refresh()->name)->toBe('First renamed')
        ->and($first->description)->toBe('Now with a description')
        ->and(AuditLog::where('action', 'migration_project.updated')->sole()->metadata['previous_name'])->toBe('First');
});

test('a dba adds a PostgreSQL, MySQL or MariaDB connection of the team as a target', function (string $driver) {
    ['team' => $team, 'dba' => $dba] = projectServiceTeam();
    $project = MigrationProject::factory()->create(['team_id' => $team->id]);
    $connection = Connection::factory()->create(['team_id' => $team->id, 'driver' => $driver]);

    $target = app(MigrationProjectService::class)->addTarget($project, $connection, $dba);

    expect($target->project_id)->toBe($project->id)
        ->and($target->connection_id)->toBe($connection->id)
        ->and($target->state->value)->toBe('ready')
        ->and(AuditLog::where('action', 'migration_target.added')->sole()->connection_id)->toBe($connection->id);
})->with(['pgsql', 'mysql', 'mariadb']);

test('a connection of another team cannot become a target', function () {
    ['team' => $team, 'dba' => $dba] = projectServiceTeam();
    $project = MigrationProject::factory()->create(['team_id' => $team->id]);
    $foreign = Connection::factory()->create(['team_id' => Team::factory()->create()->id]);

    expect(fn () => app(MigrationProjectService::class)->addTarget($project, $foreign, $dba))->toThrow(ValidationException::class)
        ->and(MigrationTarget::count())->toBe(0);
});

test('SQL Server and SQLite connections cannot become targets', function (string $driver) {
    ['team' => $team, 'dba' => $dba] = projectServiceTeam();
    $project = MigrationProject::factory()->create(['team_id' => $team->id]);
    $connection = Connection::factory()->create(['team_id' => $team->id, 'driver' => $driver]);

    expect(fn () => app(MigrationProjectService::class)->addTarget($project, $connection, $dba))->toThrow(ValidationException::class)
        ->and(MigrationTarget::count())->toBe(0);
})->with(['sqlsrv', 'sqlite']);

test('a connection is a target of a project only once, and only a dba adds one', function () {
    ['team' => $team, 'dba' => $dba, 'developer' => $developer] = projectServiceTeam();
    $project = MigrationProject::factory()->create(['team_id' => $team->id]);
    $connection = Connection::factory()->create(['team_id' => $team->id]);
    $service = app(MigrationProjectService::class);

    expect(fn () => $service->addTarget($project, $connection, $developer))->toThrow(AuthorizationException::class);

    $service->addTarget($project, $connection, $dba);

    expect(fn () => $service->addTarget($project, $connection, $dba))->toThrow(ValidationException::class)
        ->and(MigrationTarget::count())->toBe(1);

    // The same connection may be a target of another project.
    $other = MigrationProject::factory()->create(['team_id' => $team->id]);

    expect($service->addTarget($other, $connection, $dba)->project_id)->toBe($other->id);
});

test('the targets of a project share one SQL dialect', function () {
    ['team' => $team, 'dba' => $dba] = projectServiceTeam();
    $project = MigrationProject::factory()->create(['team_id' => $team->id]);
    $service = app(MigrationProjectService::class);

    $service->addTarget($project, Connection::factory()->create(['team_id' => $team->id, 'driver' => 'pgsql']), $dba);

    expect(fn () => $service->addTarget($project, Connection::factory()->create(['team_id' => $team->id, 'driver' => 'mysql']), $dba))
        ->toThrow(ValidationException::class);

    $mysqlProject = MigrationProject::factory()->create(['team_id' => $team->id]);
    $service->addTarget($mysqlProject, Connection::factory()->create(['team_id' => $team->id, 'driver' => 'mysql']), $dba);

    // MySQL and MariaDB share a dialect.
    expect($service->addTarget($mysqlProject, Connection::factory()->create(['team_id' => $team->id, 'driver' => 'mariadb']), $dba))
        ->toBeInstanceOf(MigrationTarget::class);
});

test('a dba removes a target that has no run and an empty ledger', function () {
    ['team' => $team, 'dba' => $dba, 'developer' => $developer] = projectServiceTeam();
    $target = MigrationTarget::factory()->create(['project_id' => MigrationProject::factory()->create(['team_id' => $team->id])->id]);
    $service = app(MigrationProjectService::class);

    expect(fn () => $service->removeTarget($target, $developer))->toThrow(AuthorizationException::class)
        ->and(MigrationTarget::count())->toBe(1);

    $service->removeTarget($target, $dba);

    expect(MigrationTarget::count())->toBe(0)
        ->and(AuditLog::where('action', 'migration_target.removed')->count())->toBe(1);
});

test('a target with an open run cannot be removed', function (MigrationRunStatus $status) {
    ['team' => $team, 'dba' => $dba] = projectServiceTeam();
    $target = MigrationTarget::factory()->create(['project_id' => MigrationProject::factory()->create(['team_id' => $team->id])->id]);
    MigrationRun::factory()->status($status)->create(['project_id' => $target->project_id, 'connection_id' => $target->connection_id]);

    expect(fn () => app(MigrationProjectService::class)->removeTarget($target, $dba))->toThrow(ValidationException::class)
        ->and(MigrationTarget::count())->toBe(1);
})->with([MigrationRunStatus::Pending, MigrationRunStatus::Approved, MigrationRunStatus::Queued, MigrationRunStatus::Running]);

test('a target that holds a ledger cannot be removed, however old the run is', function () {
    ['team' => $team, 'dba' => $dba] = projectServiceTeam();
    $target = MigrationTarget::factory()->create(['project_id' => MigrationProject::factory()->create(['team_id' => $team->id])->id]);
    $migration = ProjectMigration::factory()->published(1)->create(['project_id' => $target->project_id]);
    $run = MigrationRun::factory()->create([
        'project_id' => $target->project_id,
        'connection_id' => $target->connection_id,
        'kind' => MigrationRunKind::Apply,
        'status' => MigrationRunStatus::Succeeded,
    ]);
    MigrationStep::factory()->create(['run_id' => $run->id, 'migration_id' => $migration->id, 'status' => MigrationStepStatus::Applied]);

    expect(fn () => app(MigrationProjectService::class)->removeTarget($target, $dba))->toThrow(ValidationException::class)
        ->and(MigrationTarget::count())->toBe(1)
        ->and(AuditLog::where('action', 'migration_target.removed')->count())->toBe(0);
});

test('a locked target cannot be removed', function () {
    ['team' => $team, 'dba' => $dba] = projectServiceTeam();
    $target = MigrationTarget::factory()->locked(MigrationLockReason::Failed)->create([
        'project_id' => MigrationProject::factory()->create(['team_id' => $team->id])->id,
    ]);

    expect(fn () => app(MigrationProjectService::class)->removeTarget($target, $dba))->toThrow(ValidationException::class)
        ->and(MigrationTarget::count())->toBe(1);
});
