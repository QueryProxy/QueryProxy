<?php

namespace Database\Factories;

use App\Models\MigrationProject;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MigrationProject>
 */
class MigrationProjectFactory extends Factory
{
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'name' => fake()->unique()->words(2, true),
            'description' => null,
            'created_by' => User::factory(),
        ];
    }
}
