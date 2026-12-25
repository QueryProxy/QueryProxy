<?php

use App\Enums\MigrationRunStatus;
use App\Models\MigrationProject;
use App\Models\MigrationRun;
use App\Models\ProjectMigration;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Tests\Support\MigrationRunWorld;

/**
 * One user per role in the project's team, a dba of another team, a user
 * without a team and a system admin.
 *
 * @return array<string, User>
 */
function policyUsers(Team $team): array
{
    $users = [];

    foreach (['dba', 'developer', 'auditor'] as $role) {
        $users[$role] = User::factory()->create();
        $team->users()->attach($users[$role], ['role' => $role]);
    }

    $otherTeam = Team::factory()->create();
    $users['foreignDba'] = User::factory()->create();
    $otherTeam->users()->attach($users['foreignDba'], ['role' => 'dba']);
    $users['stranger'] = User::factory()->create();
    $users['admin'] = User::factory()->create(['is_admin' => true]);

    return $users;
}

/**
 * @param  array<string, User>  $users
 * @param  list<string>  $allowed  the keys of $users that may
 */
function expectOnly(array $users, array $allowed, string $ability, mixed $arguments): void
{
    foreach ($users as $name => $user) {
        expect(Gate::forUser($user)->allows($ability, $arguments))->toBe(in_array($name, $allowed, true), "{$ability} for {$name}");
    }
}

test('only a dba of the team and a system admin manage projects, targets and baselines', function () {
    $team = Team::factory()->create();
    $project = MigrationProject::factory()->create(['team_id' => $team->id]);
    $users = policyUsers($team);

    expectOnly($users, ['dba', 'admin'], 'create', [MigrationProject::class, $team]);
    expectOnly($users, ['dba', 'admin'], 'update', $project);
    expectOnly($users, ['dba', 'admin'], 'manageTargets', $project);
    expectOnly($users, ['dba', 'admin'], 'baseline', $project);
});

test('every member of the team sees the project; strangers and other teams do not', function () {
    $team = Team::factory()->create();
    $project = MigrationProject::factory()->create(['team_id' => $team->id]);
    $users = policyUsers($team);

    expectOnly($users, ['dba', 'developer', 'auditor', 'admin'], 'view', $project);
    expectOnly($users, ['dba', 'developer', 'auditor', 'admin'], 'viewAny', [MigrationProject::class, $team]);
});

test('a dba and a developer write, publish and withdraw migrations; an auditor only sees them', function () {
    $team = Team::factory()->create();
    $project = MigrationProject::factory()->create(['team_id' => $team->id]);
    $migration = ProjectMigration::factory()->create(['project_id' => $project->id]);
    $users = policyUsers($team);

    $writers = ['dba', 'developer', 'admin'];

    expectOnly($users, $writers, 'create', [ProjectMigration::class, $project]);
    expectOnly($users, $writers, 'update', $migration);
    expectOnly($users, $writers, 'publish', $migration);
    expectOnly($users, $writers, 'withdraw', $migration);
    expectOnly($users, $writers, 'viewRawSql', $migration);
    expectOnly($users, ['dba', 'developer', 'auditor', 'admin'], 'view', $migration);
});

test('the requester and the dbas of the team stop a running run; a locked target is resolved by a dba only', function () {
    $world = MigrationRunWorld::make();
    $run = $world->pendingRun();
    $users = ['writer' => $world->writer, 'reader' => $world->reader, 'dba' => $world->dba, 'auditor' => $world->auditor, 'admin' => $world->admin];

    // Not before the run is queued or running.
    expectOnly($users, ['admin'], 'stop', $run);

    $run->forceFill(['status' => MigrationRunStatus::Running])->save();

    expectOnly($users, ['writer', 'dba', 'admin'], 'stop', $run);
    expectOnly($users, ['dba', 'admin'], 'resolve', [MigrationRun::class, $world->target]);

    $run->forceFill(['status' => MigrationRunStatus::Failed])->save();

    expectOnly($users, ['admin'], 'stop', $run);
});
