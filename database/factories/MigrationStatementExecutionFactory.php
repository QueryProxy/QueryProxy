<?php

namespace Database\Factories;

use App\Enums\MigrationStatementStatus;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MigrationStatementExecution>
 */
class MigrationStatementExecutionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'step_id' => MigrationStep::factory(),
            'ordinal' => 1,
            'status' => MigrationStatementStatus::Started,
            'started_at' => now(),
        ];
    }
}
