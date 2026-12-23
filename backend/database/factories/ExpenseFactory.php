<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * @extends Factory<Expense>
 */
class ExpenseFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * @var class-string<Model>
     */
    protected $model = Expense::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $tenant = Tenant::factory()->create();
        $category = ExpenseCategory::factory()->create(['tenant_id' => $tenant->id]);

        return [
            'expense_id' => 'EXP-'.Str::upper(Str::random(8)),
            'expense_category_id' => $category->id,
            'tenant_id' => $tenant->id,
            'reference_number' => 'REF-'.fake()->numerify('######'),
            'amount_bdt' => fake()->randomFloat(2, 100, 10000),
            'vat_amount_bdt' => fake()->randomFloat(2, 0, 1500),
            'total_bdt' => fake()->randomFloat(2, 100, 11500),
            'description' => fake()->sentence(),
            'paid_by' => fake()->randomElement(['cash', 'bank', 'mfs']),
            'payment_method' => fake()->randomElement(['cash', 'bkash', 'nagad', 'bank_transfer', 'card']),
            'expense_date' => fake()->date(),
            'payment_date' => fake()->optional()->date(),
            'is_reimbursable' => fake()->boolean(),
            'is_tax_deductible' => fake()->boolean(),
        ];
    }
}
