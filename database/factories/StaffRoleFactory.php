<?php

namespace Database\Factories;

use App\Models\StaffRole;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<StaffRole>
 */
class StaffRoleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => 'role_'.strtolower((string) Str::ulid()),
            'name' => fake()->unique()->jobTitle(),
            'permissions' => ['analytics.read'],
            'revision' => 1,
        ];
    }
}
