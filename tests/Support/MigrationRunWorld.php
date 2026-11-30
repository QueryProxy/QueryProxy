<?php

namespace Tests\Support;

use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Models\Connection;
use App\Models\MigrationProject;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Models\ProjectMigration;
use App\Models\Team;
use App\Models\User;
use App\Services\Migrations\Contracts\DispatchesMigrationSteps;

/**
 * One team with a migration project, one target and published migrations
 * 1..$count, plus one user per role. The step dispatcher is replaced by a
 * recording fake, because the real one belongs to the execution phase.
 */
class MigrationRunWorld
{
    public Team $team;

    public MigrationProject $project;

    public MigrationTarget $target;

    public Connection $connection;

    /** @var array<int, ProjectMigration> */
    public array $migrations = [];

    public User $dba;

    public User $otherDba;

    public User $writer;

    public User $reader;

    public User $auditor;

    public User $admin;

    public object $dispatcher;

    public static function make(int $count = 3): self
    {
        $world = new self;

        $world->team = Team::factory()->create();
        $world->project = MigrationProject::factory()->create(['team_id' => $world->team->id]);
        $world->target = MigrationTarget::factory()->create(['project_id' => $world->project->id]);
        $world->connection = $world->target->connection;

        foreach (['dba' => 'dba', 'otherDba' => 'dba', 'writer' => 'developer', 'reader' => 'developer', 'auditor' => 'auditor'] as $property => $role) {
            $world->{$property} = User::factory()->create();
            $world->team->users()->attach($world->{$property}, ['role' => $role]);
        }

        $world->admin = User::factory()->create(['is_admin' => true]);

        $world->connection->grantedUsers()->attach($world->writer, ['access_level' => 'write']);
        $world->connection->grantedUsers()->attach($world->reader, ['access_level' => 'read']);

        for ($sequence = 1; $sequence <= $count; $sequence++) {
            $world->migrations[$sequence] = ProjectMigration::factory()->published($sequence)->create([
                'project_id' => $world->project->id,
                'down_sql' => 'DROP TABLE t'.$sequence,
            ]);
        }

        $world->dispatcher = new class implements DispatchesMigrationSteps
        {
            /** @var list<int> ids of the steps handed over, in order */
            public array $dispatched = [];

            public function dispatchStep(MigrationStep $step): void
            {
                $this->dispatched[] = $step->id;
            }
        };

        app()->instance(DispatchesMigrationSteps::class, $world->dispatcher);

        return $world;
    }

    /** A pending run on the target that holds the target, as the run service leaves it. */
    public function pendingRun(?User $requester = null, int $from = 1, int $to = 1, MigrationRunKind $kind = MigrationRunKind::Apply): MigrationRun
    {
        $run = MigrationRun::factory()->create([
            'project_id' => $this->project->id,
            'connection_id' => $this->connection->id,
            'kind' => $kind,
            'status' => MigrationRunStatus::Pending,
            'from_sequence' => $from,
            'to_sequence' => $to,
            'requested_by' => ($requester ?? $this->writer)->id,
        ]);

        $this->target->forceFill(['active_run_id' => $run->id])->save();

        return $run;
    }
}
