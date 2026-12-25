<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Invoice;
use App\Models\Nas;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Phase 7: Demo Seeder
 * Seeds the database idempotently for single-node demo deployment.
 * Re-running never duplicates or wipes data (uses firstOrCreate/updateOrCreate).
 * MIKROTIK_MOCK=true compatible. RFC 5737 IPs for mock NAS devices.
 * Non-production demo admin user clearly marked demo-only.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $ctx = app(TenantContext::class);
        $ctx->setSuperAdmin(true);
        PostgresTenantGuc::setSuperAdmin(true);

        try {
            $this->seedDemoData();
        } finally {
            $ctx->reset();
            PostgresTenantGuc::clear();
        }
    }

    private function seedDemoData(): void
    {
        // --- 2 sample Tenants with distinct slugs/branding ---
        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'sbnetworks'],
            [
                'name' => 'SB Networks',
                'type' => 'enterprise',
                'status' => 'active',
            ]
        );

        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'demoisp'],
            [
                'name' => 'Demo ISP',
                'type' => 'residential',
                'status' => 'active',
            ]
        );

        PostgresTenantGuc::setSuperAdmin(true);

        // --- 3 Packages with NBR 5% VAT metadata ---
        Package::firstOrCreate(
            ['name' => 'Home 20M', 'tenant_id' => $tenant1->id],
            [
                'rate_limit' => '20 Mbps',
                'price_bdt' => 500.00,
                'validity_days' => 30,
                'data_limit_gb' => 20,
                'description' => 'Home 20M plan with NBR 5% VAT metadata',
                'vat_rate_percent' => 5.00,
            ]
        );

        Package::firstOrCreate(
            ['name' => 'Pro 50M', 'tenant_id' => $tenant1->id],
            [
                'rate_limit' => '50 Mbps',
                'price_bdt' => 1000.00,
                'validity_days' => 30,
                'data_limit_gb' => 50,
                'description' => 'Pro 50M plan with NBR 5% VAT metadata',
                'vat_rate_percent' => 5.00,
            ]
        );

        Package::firstOrCreate(
            ['name' => 'Corporate 100M', 'tenant_id' => $tenant2->id],
            [
                'rate_limit' => '100 Mbps',
                'price_bdt' => 2000.00,
                'validity_days' => 30,
                'data_limit_gb' => 100,
                'description' => 'Corporate 100M plan with NBR 5% VAT metadata',
                'vat_rate_percent' => 5.00,
            ]
        );

        // --- 2 Mock NAS devices (MIKROTIK_MOCK=true compatible, RFC 5737 IPs) ---
        // `nasname` is the RADIUS client identifier and MUST hold the device IP
        // address: ClientsConfGenerator renders it as the clients.conf ipaddr and
        // validates it as an IP, rejecting 0.0.0.0/wildcards/invalid values
        // fail-closed. `server` is the FreeRADIUS virtual-server label, not an
        // address. An earlier revision stored a hostname in nasname and the IP in
        // `server`, which made the rendered clients.conf unusable.
        Nas::withoutGlobalScopes()
            ->whereIn('nasname', ['mikrotik-demo-1', 'mikrotik-demo-2'])
            ->delete();

        Nas::firstOrCreate(
            ['nasname' => '203.0.113.10', 'tenant_id' => $tenant1->id],
            [
                'shortname' => 'mikrotik-1',
                'type' => 'mikrotik',
                'ports' => 2,
                'secret' => 'demo1234',
                'coa_port' => 3799,
                'description' => 'Mock MikroTik NAS device (RFC 5737)',
                'server' => 'default',
                'vendor' => 'mikrotik',
                'vendor_type' => 'mikrotik',
                'transport_protocol' => 'udp',
            ]
        );

        Nas::firstOrCreate(
            ['nasname' => '203.0.113.11', 'tenant_id' => $tenant2->id],
            [
                'shortname' => 'mikrotik-2',
                'type' => 'mikrotik',
                'ports' => 2,
                'secret' => 'demo5678',
                'coa_port' => 3799,
                'description' => 'Mock MikroTik NAS device (RFC 5737)',
                'server' => 'default',
                'vendor' => 'mikrotik',
                'vendor_type' => 'mikrotik',
                'transport_protocol' => 'udp',
            ]
        );

        PostgresTenantGuc::setSuperAdmin(true);

        // --- 10 Subscribers + active Subscriptions + sample Invoices/Payments ---
        // 5 subscribers for SB Networks (Home 20M + Pro 50M)
        $homePackage = Package::withoutGlobalScopes()->where('name', 'Home 20M')->firstOrFail();
        $proPackage = Package::withoutGlobalScopes()->where('name', 'Pro 50M')->firstOrFail();

        // Subscriber 1: Home 20M
        $sub1 = Subscriber::firstOrCreate(
            ['subscriber_id' => '011ce400-e977-4add-8dea-5352af83e98c', 'tenant_id' => $tenant1->id, 'tariff_id' => $homePackage->package_id],
            [
                'username' => 'user001-sb',
                'mac_address' => '00:11:22:33:44:55',
                'vlan_id' => 10,
                'bandwidth_profile' => '20m',
                'status' => 'active',
                'expires_at' => now()->addDays(30),
                'auto_pay_enabled' => true,
                'pro_rata_balance' => 0.00,
            ]
        );

        // Subscriber 2: Home 20M
        $sub2 = Subscriber::firstOrCreate(
            ['subscriber_id' => '011ce400-e977-4add-8dea-5352af83e98d', 'tenant_id' => $tenant1->id, 'tariff_id' => $homePackage->package_id],
            [
                'username' => 'user002-sb',
                'mac_address' => '00:11:22:33:44:56',
                'vlan_id' => 10,
                'bandwidth_profile' => '20m',
                'status' => 'active',
                'expires_at' => now()->addDays(30),
                'auto_pay_enabled' => true,
                'pro_rata_balance' => 0.00,
            ]
        );

        // Subscriber 3: Pro 50M
        $sub3 = Subscriber::firstOrCreate(
            ['subscriber_id' => '011ce400-e977-4add-8dea-5352af83e98e', 'tenant_id' => $tenant1->id, 'tariff_id' => $proPackage->package_id],
            [
                'username' => 'user003-sb',
                'mac_address' => '00:11:22:33:44:57',
                'vlan_id' => 20,
                'bandwidth_profile' => '50m',
                'status' => 'active',
                'expires_at' => now()->addDays(30),
                'auto_pay_enabled' => true,
                'pro_rata_balance' => 0.00,
            ]
        );

        // Subscriber 4: Pro 50M
        $sub4 = Subscriber::firstOrCreate(
            ['subscriber_id' => '011ce400-e977-4add-8dea-5352af83e98f', 'tenant_id' => $tenant1->id, 'tariff_id' => $proPackage->package_id],
            [
                'username' => 'user004-sb',
                'mac_address' => '00:11:22:33:44:58',
                'vlan_id' => 20,
                'bandwidth_profile' => '50m',
                'status' => 'active',
                'expires_at' => now()->addDays(30),
                'auto_pay_enabled' => true,
                'pro_rata_balance' => 0.00,
            ]
        );

        // Subscriber 5: Pro 50M
        $sub5 = Subscriber::firstOrCreate(
            ['subscriber_id' => '011ce400-e977-4add-8dea-5352af83e990', 'tenant_id' => $tenant1->id, 'tariff_id' => $proPackage->package_id],
            [
                'username' => 'user005-sb',
                'mac_address' => '00:11:22:33:44:59',
                'vlan_id' => 20,
                'bandwidth_profile' => '50m',
                'status' => 'active',
                'expires_at' => now()->addDays(30),
                'auto_pay_enabled' => true,
                'pro_rata_balance' => 0.00,
            ]
        );

        PostgresTenantGuc::setSuperAdmin(true);

        // 5 subscribers for Demo ISP (Corporate 100M)
        $corpPackage = Package::withoutGlobalScopes()->where('name', 'Corporate 100M')->firstOrFail();

        // Subscriber 6: Corporate 100M
        $sub6 = Subscriber::firstOrCreate(
            ['subscriber_id' => '011ce400-e977-4add-8dea-5352af83e991', 'tenant_id' => $tenant2->id, 'tariff_id' => $corpPackage->package_id],
            [
                'username' => 'user006-dp',
                'mac_address' => '00:11:22:33:44:60',
                'vlan_id' => 30,
                'bandwidth_profile' => '100m',
                'status' => 'active',
                'expires_at' => now()->addDays(30),
                'auto_pay_enabled' => true,
                'pro_rata_balance' => 0.00,
            ]
        );

        // Subscriber 7: Corporate 100M
        $sub7 = Subscriber::firstOrCreate(
            ['subscriber_id' => '011ce400-e977-4add-8dea-5352af83e992', 'tenant_id' => $tenant2->id, 'tariff_id' => $corpPackage->package_id],
            [
                'username' => 'user007-dp',
                'mac_address' => '00:11:22:33:44:61',
                'vlan_id' => 30,
                'bandwidth_profile' => '100m',
                'status' => 'active',
                'expires_at' => now()->addDays(30),
                'auto_pay_enabled' => true,
                'pro_rata_balance' => 0.00,
            ]
        );

        // Subscriber 8: Corporate 100M
        $sub8 = Subscriber::firstOrCreate(
            ['subscriber_id' => '011ce400-e977-4add-8dea-5352af83e993', 'tenant_id' => $tenant2->id, 'tariff_id' => $corpPackage->package_id],
            [
                'username' => 'user008-dp',
                'mac_address' => '00:11:22:33:44:62',
                'vlan_id' => 30,
                'bandwidth_profile' => '100m',
                'status' => 'active',
                'expires_at' => now()->addDays(30),
                'auto_pay_enabled' => true,
                'pro_rata_balance' => 0.00,
            ]
        );

        // Subscriber 9: Corporate 100M
        $sub9 = Subscriber::firstOrCreate(
            ['subscriber_id' => '011ce400-e977-4add-8dea-5352af83e994', 'tenant_id' => $tenant2->id, 'tariff_id' => $corpPackage->package_id],
            [
                'username' => 'user009-dp',
                'mac_address' => '00:11:22:33:44:63',
                'vlan_id' => 30,
                'bandwidth_profile' => '100m',
                'status' => 'active',
                'expires_at' => now()->addDays(30),
                'auto_pay_enabled' => true,
                'pro_rata_balance' => 0.00,
            ]
        );

        // Subscriber 10: Corporate 100M
        $sub10 = Subscriber::firstOrCreate(
            ['subscriber_id' => '011ce400-e977-4add-8dea-5352af83e995', 'tenant_id' => $tenant2->id, 'tariff_id' => $corpPackage->package_id],
            [
                'username' => 'user010-dp',
                'mac_address' => '00:11:22:33:44:64',
                'vlan_id' => 30,
                'bandwidth_profile' => '100m',
                'status' => 'active',
                'expires_at' => now()->addDays(30),
                'auto_pay_enabled' => true,
                'pro_rata_balance' => 0.00,
            ]
        );

        // Sample Invoices and Payments for each subscriber
        $subscribers = [
            $sub1, $sub2, $sub3, $sub4, $sub5,
            $sub6, $sub7, $sub8, $sub9, $sub10,
        ];

        /** @var Subscriber $sub */
        foreach ($subscribers as $sub) {
            // Create invoice for each subscriber
            $invoice = Invoice::firstOrCreate(
                ['invoice_id' => $sub->subscriber_id, 'subscriber_id' => $sub->subscriber_id, 'tenant_id' => $sub->tenant_id],
                [
                    'amount_bdt' => 1500.00,
                    'subtotal_bdt' => 1428.57,
                    'vat_rate_percent' => 5.00,
                    'vat_amount_bdt' => 71.43,
                    'total_bdt' => 1500.00,
                    'status' => 'unpaid',
                    'due_date' => now()->addDays(30),
                ]
            );

            // Create payment for the invoice
            $payment = Payment::firstOrCreate(
                ['invoice_id' => $invoice->invoice_id, 'subscriber_id' => $sub->subscriber_id],
                [
                    'amount_bdt' => 1500.00,
                    'gateway' => 'bank_transfer',
                    'trx_id' => 'trx_'.Str::random(16),
                    'status' => 'completed',
                    'paid_at' => now()->subDays(5),
                ]
            );
        }

        // --- Non-production demo admin user (clearly marked demo-only) ---
        User::firstOrCreate(
            ['email' => 'admin.demo@sbnetworks.bd'],
            [
                'name' => 'Demo Admin User',
                'password' => Hash::make('DemoAdmin@2026!'),
                'email_verified_at' => now(),
                'tenant_id' => $tenant1->id,
                'role' => 'Super Admin',
                'status' => 'active',
                // Deliberately not adding is_demo_user to fillable; marked via email domain
            ]
        );

        $this->command->info('Demo seeder completed idempotently.');
    }
}
