<?php

namespace Database\Factories;

use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Models\Connection;
use App\Models\MigrationProject;
use App\Models\MigrationRun;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MigrationRun>
 */
class MigrationRunFactory extends Factory
{
    public function definition(): array
    {
        return [
            'project_id' => MigrationProject::factory(),
            // The run's connection belongs to the project's team.
            'connection_id' => fn (array $attributes) => Connection::factory()->create([
                'team_id' => MigrationProject::query()->findOrFail($attributes['project_id'])->team_id,
            ])->id,
            'kind' => MigrationRunKind::Apply,
            'status' => MigrationRunStatus::Pending,
            'from_sequence' => 1,
            'to_sequence' => 1,
            'requested_by' => User::factory(),
        ];
    }

    public function status(MigrationRunStatus $status): static
    {
        return $this->state(['status' => $status]);
    }

    public function kind(MigrationRunKind $kind): static
    {
        return $this->state(['kind' => $kind]);
    }
}
