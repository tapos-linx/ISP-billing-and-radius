<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Phase 7: Customer Demo User
 * Creates a restricted Customer Demo User with read/preview access only.
 * This user can explore the dashboard safely without altering Super Admin credentials or system settings.
 */
class DemoUserSeeder extends Seeder
{
    public function run(): void
    {
        // Idempotently create/update the Customer Demo User
        User::firstOrCreate(
            ['email' => 'demo@sbnetworks.bd'],
            [
                'name' => 'Customer Demo User',
                'password' => Hash::make('DemoClient2026!'),
                'email_verified_at' => now(),
                'tenant_id' => 1,
                'role' => 'ResellerAgent', // Restricted role with read/preview permissions
                'status' => 'active',
            ]
        );

        // Log creation
        $this->command->info('Customer Demo User seeded: demo@sbnetworks.bd');
    }
}
