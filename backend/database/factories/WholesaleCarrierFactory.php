<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\WholesaleCarrier;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WholesaleCarrier>
 */
class WholesaleCarrierFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'carrier_id' => Str::uuid(),
            'tenant_id' => 1,
            'carrier_name' => fake()->company(),
            'carrier_code' => 'CC'.Str::random(3),
            'account_number' => fake()->randomNumber(),
            'rate_per_mbps_bdt' => fake()->randomFloat(2, 100, 10000),
            'status' => 'active',
            'created_at' => now(),
        ];
    }
}
