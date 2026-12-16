<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ExpenseCategory;
use App\Models\SupplierInvoice;
use App\Models\Tenant;
use App\Models\Vendor;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SupplierInvoice>
 */
class SupplierInvoiceFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * @var class-string<\Illuminate\Database\Eloquent\Model>
     */
    protected $model = SupplierInvoice::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $tenant = Tenant::factory()->create();
        $vendor = Vendor::factory()->create(['tenant_id' => $tenant->id]);
        $category = ExpenseCategory::factory()->create(['tenant_id' => $tenant->id]);
        $subtotal = fake()->randomFloat(2, 1000, 50000);
        $discount = fake()->randomFloat(2, 0, 1000);
        $vat = fake()->randomFloat(2, 0, 7500);

        return [
            'invoice_id' => 'SI-' . fake()->numerify('########'),
            'vendor_id' => $vendor->id,
            'tenant_id' => $tenant->id,
            'expense_category_id' => $category->id,
            'reference_number' => 'REF-' . fake()->numerify('######'),
            'subtotal_bdt' => $subtotal,
            'discount_amount_bdt' => $discount,
            'vat_amount_bdt' => $vat,
            'total_bdt' => $subtotal - $discount + $vat,
            'description' => fake()->sentence(),
            'status' => fake()->randomElement(['draft', 'sent', 'paid', 'partial', 'overdue', 'cancelled']),
            'invoice_date' => fake()->date(),
            'due_date' => fake()->optional()->dateBetween('+1 day', '+60 days'),
            'paid_date' => fake()->optional()->date(),
            'payment_method' => fake()->randomElement(['cash', 'bkash', 'nagad', 'bank_transfer', 'card']),
        ];
    }
}
