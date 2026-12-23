<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Subzone;
use App\Models\Zone;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Laravel 11 factory for the Subzone model (P0-4 Geographic Hierarchy).
 *
 * @extends Factory<Subzone>
 */
class SubzoneFactory extends Factory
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
            'zone_id' => Zone::factory(),
            'code' => fake()->unique()->lexify('SUBZONE_???'),
            'name' => fake()->city().' Subzone',
            'description' => fake()->sentence(),
            'status' => 'active',
            'latitude' => fake()->latitude(),
            'longitude' => fake()->longitude(),
            'metadata' => null,
        ];
    }

    /**
     * Indicate the subzone is inactive.
     */
    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'inactive',
        ]);
    }
}
