<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ResellerWallet;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ResellerWallet>
 */
class ResellerWalletFactory extends Factory
{
    protected $model = ResellerWallet::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'wallet_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'reseller_id' => $this->faker->unique()->numberBetween(1000, 999999),
            'balance_bdt' => 0.0,
            'credit_limit_bdt' => 0.0,
            'commission_rate_pct' => 15.0,
            'status' => 'active',
            'parent_wallet_id' => null,
            'hierarchy_depth' => 0,
            'override_commission_pct' => null,
            'updated_at' => now(),
        ];
    }
}
