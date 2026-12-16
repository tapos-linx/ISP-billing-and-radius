<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ExpenseCategory;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * @extends Factory<ExpenseCategory>
 */
class ExpenseCategoryFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * @var class-string<Model>
     */
    protected $model = ExpenseCategory::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $tenant = Tenant::factory()->create();

        return [
            'code' => Str::upper(fake()->unique()->word()),
            'name' => fake()->randomElement([
                'Electricity',
                'Rent',
                'Travel',
                'Office Supplies',
                'Marketing',
                'Maintenance',
                'Internet',
                'Utilities',
            ]),
            'type' => fake()->randomElement(['operating', 'capital', 'tax']),
            'is_active' => true,
            'tenant_id' => $tenant->id,
        ];
    }
}
