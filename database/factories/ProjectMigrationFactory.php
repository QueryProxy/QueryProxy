<?php

namespace Database\Factories;

use App\Enums\MigrationTxMode;
use App\Enums\ProjectMigrationStatus;
use App\Models\MigrationProject;
use App\Models\ProjectMigration;
use App\Models\User;
use App\Services\Migrations\MigrationChecksum;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectMigration>
 */
class ProjectMigrationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'project_id' => MigrationProject::factory(),
            'sequence' => null,
            'title' => fake()->unique()->words(3, true),
            'status' => ProjectMigrationStatus::Draft,
            'up_sql' => 'ALTER TABLE users ADD COLUMN nickname VARCHAR(50)',
            'down_sql' => null,
            'created_by' => User::factory(),
        ];
    }

    /**
     * A published migration with the given number. The checksum is the one the
     * authoring service freezes at publish time (MigrationChecksum).
     */
    public function published(int $sequence = 1, MigrationTxMode $txMode = MigrationTxMode::Transactional): static
    {
        return $this->state(fn (array $attributes) => [
            'sequence' => $sequence,
            'status' => ProjectMigrationStatus::Published,
            'tx_mode' => $txMode,
            'checksum' => MigrationChecksum::for($attributes['up_sql'] ?? '', $attributes['down_sql'] ?? null),
            'published_at' => now(),
        ]);
    }

    public function withdrawn(int $sequence = 1): static
    {
        return $this->published($sequence)->state([
            'status' => ProjectMigrationStatus::Withdrawn,
            'withdrawn_at' => now(),
        ]);
    }
}
