<?php

namespace Tests\Support;

use App\Models\Connection;
use App\Models\MigrationProject;
use App\Models\MigrationTarget;
use App\Models\Team;
use App\Models\User;

/**
 * The fixture of the migration screens' tests: the feature switched on, a team
 * with one user per role, and a project with a single target of the given driver.
 */
class MigrationUiWorld
{
    /**
     * @return array{team: Team, project: MigrationProject, dba: User, developer: User, auditor: User}
     */
    public static function make(string $driver = 'pgsql'): array
    {
        config(['queryproxy.migrations.enabled' => true]);

        $team = Team::factory()->create();
        $users = [];

        foreach (['dba', 'developer', 'auditor'] as $role) {
            $users[$role] = User::factory()->create();
            $team->users()->attach($users[$role], ['role' => $role]);
        }

        session(['current_team_id' => $team->id]);

        $project = MigrationProject::factory()->create(['team_id' => $team->id, 'name' => 'orders-schema']);
        $connection = Connection::factory()->create(['team_id' => $team->id, 'name' => 'orders-prod', 'driver' => $driver]);
        MigrationTarget::factory()->create(['project_id' => $project->id, 'connection_id' => $connection->id]);

        return ['team' => $team, 'project' => $project, ...$users];
    }
}
