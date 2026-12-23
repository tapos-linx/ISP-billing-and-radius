<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Branch;
use App\Models\DistributionBox;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Laravel 11 factory for the DistributionBox model (P0-4 Geographic Hierarchy).
 *
 * @extends Factory<DistributionBox>
 */
class DistributionBoxFactory extends Factory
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
            'branch_id' => Branch::factory(),
            'code' => fake()->unique()->lexify('DB_???'),
            'name' => fake()->company().' Distribution Box',
            'address' => fake()->address(),
            'total_ports' => 24,
            'used_ports' => 0,
            'reserved_ports' => 0,
            'box_type' => 'fiber',
            'status' => 'active',
            'latitude' => fake()->latitude(),
            'longitude' => fake()->longitude(),
            'notes' => null,
            'metadata' => null,
        ];
    }

    /**
     * Indicate the box is full (no available ports).
     */
    public function full(): static
    {
        return $this->state(fn (array $attributes) => [
            'used_ports' => $attributes['total_ports'],
            'status' => 'full',
        ]);
    }

    /**
     * Indicate the box is near capacity (>= 80% utilization).
     */
    public function nearCapacity(): static
    {
        return $this->state(fn (array $attributes) => [
            'used_ports' => (int) ceil($attributes['total_ports'] * 0.8),
            'status' => 'active',
        ]);
    }
}
