<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PurchaseOrder;
use App\Models\Tenant;
use App\Models\Vendor;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PurchaseOrder>
 */
class PurchaseOrderFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * @var class-string<\Illuminate\Database\Eloquent\Model>
     */
    protected $model = PurchaseOrder::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $tenant = Tenant::factory()->create();
        $vendor = Vendor::factory()->create(['tenant_id' => $tenant->id]);
        $subtotal = fake()->randomFloat(2, 1000, 50000);
        $discount = fake()->randomFloat(2, 0, 1000);
        $vat = fake()->randomFloat(2, 0, 7500);

        return [
            'po_number' => 'PO-' . fake()->numerify('########'),
            'vendor_id' => $vendor->id,
            'tenant_id' => $tenant->id,
            'reference_number' => 'REF-' . fake()->numerify('######'),
            'subtotal_bdt' => $subtotal,
            'discount_amount_bdt' => $discount,
            'vat_amount_bdt' => $vat,
            'total_bdt' => $subtotal - $discount + $vat,
            'description' => fake()->sentence(),
            'status' => fake()->randomElement(['draft', 'pending', 'approved', 'received', 'cancelled']),
            'order_date' => fake()->date(),
            'expected_delivery_date' => fake()->optional()->dateBetween('+1 day', '+30 days'),
            'received_date' => fake()->optional()->date(),
        ];
    }
}
