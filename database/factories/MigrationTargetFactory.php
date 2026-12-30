<?php

namespace Database\Factories;

use App\Enums\MigrationLockReason;
use App\Enums\MigrationTargetState;
use App\Models\Connection;
use App\Models\MigrationProject;
use App\Models\MigrationTarget;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MigrationTarget>
 */
class MigrationTargetFactory extends Factory
{
    public function definition(): array
    {
        return [
            'project_id' => MigrationProject::factory(),
            // A target's connection belongs to the project's team.
            'connection_id' => fn (array $attributes) => Connection::factory()->create([
                'team_id' => MigrationProject::query()->findOrFail($attributes['project_id'])->team_id,
            ])->id,
            'state' => MigrationTargetState::Ready,
        ];
    }

    public function locked(MigrationLockReason $reason = MigrationLockReason::Failed): static
    {
        return $this->state([
            'state' => MigrationTargetState::Locked,
            'locked_reason' => $reason,
            'locked_at' => now(),
        ]);
    }
}
