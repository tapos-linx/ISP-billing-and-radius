<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Subzone;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Laravel 11 factory for the Branch model (P0-4 Geographic Hierarchy).
 *
 * @extends Factory<Branch>
 */
class BranchFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => 1,
            'subzone_id' => Subzone::factory(),
            'code' => fake()->unique()->lexify('BR_???'),
            'name' => fake()->company().' Branch',
            'address' => fake()->address(),
            'phone' => fake()->phoneNumber(),
            'email' => fake()->companyEmail(),
            'manager_name' => fake()->name(),
            'status' => 'active',
            'latitude' => fake()->latitude(),
            'longitude' => fake()->longitude(),
            'metadata' => null,
        ];
    }

    /**
     * Indicate the branch is inactive.
     */
    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'inactive',
        ]);
    }
}
