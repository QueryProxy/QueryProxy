<?php

namespace Database\Factories;

use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTxMode;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\ProjectMigration;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MigrationStep>
 */
class MigrationStepFactory extends Factory
{
    public function definition(): array
    {
        return [
            'run_id' => MigrationRun::factory(),
            // The step's migration belongs to the run's project.
            'migration_id' => fn (array $attributes) => ProjectMigration::factory()->published()->create([
                'project_id' => MigrationRun::query()->findOrFail($attributes['run_id'])->project_id,
            ])->id,
            'sequence' => 1,
            'tx_mode' => MigrationTxMode::Transactional,
            'status' => MigrationStepStatus::Pending,
        ];
    }

    public function status(MigrationStepStatus $status): static
    {
        return $this->state(['status' => $status]);
    }

    /** An applied step that is in the ledger. */
    public function applied(): static
    {
        return $this->state([
            'status' => MigrationStepStatus::Applied,
            'started_at' => now(),
            'finished_at' => now(),
        ]);
    }
}
