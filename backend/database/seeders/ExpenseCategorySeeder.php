<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\ExpenseCategory;
use App\Models\Tenant;
use Illuminate\Database\Seeder;

class ExpenseCategorySeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::firstOrCreate(
            ['slug' => 'sbnetworks'],
            ['name' => 'SB Networks', 'type' => 'enterprise', 'status' => 'active']
        );

        $categories = [
            ['code' => 'ELEC', 'name' => 'Electricity', 'type' => 'operating'],
            ['code' => 'RENT', 'name' => 'Rent', 'type' => 'operating'],
            ['code' => 'TRAVEL', 'name' => 'Travel', 'type' => 'operating'],
            ['code' => 'OFFICE', 'name' => 'Office Supplies', 'type' => 'operating'],
            ['code' => 'MARKET', 'name' => 'Marketing', 'type' => 'operating'],
            ['code' => 'MAINT', 'name' => 'Maintenance', 'type' => 'operating'],
            ['code' => 'INTERNET', 'name' => 'Internet', 'type' => 'operating'],
            ['code' => 'UTIL', 'name' => 'Utilities', 'type' => 'operating'],
            ['code' => 'CAPEX', 'name' => 'Capital Equipment', 'type' => 'capital'],
            ['code' => 'TAX', 'name' => 'Tax', 'type' => 'tax'],
        ];

        foreach ($categories as $category) {
            ExpenseCategory::firstOrCreate(
                ['code' => $category['code'], 'tenant_id' => $tenant->id],
                [
                    'name' => $category['name'],
                    'type' => $category['type'],
                    'is_active' => true,
                    'tenant_id' => $tenant->id,
                ]
            );
        }
    }
}
