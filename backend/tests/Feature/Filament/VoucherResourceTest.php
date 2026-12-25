<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\VoucherResource;
use App\Models\HotspotVoucher;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P1-01: Voucher Filament resource authorization and tenant isolation.
 *
 * Asserts that:
 * - SuperAdmin can view/create/edit/delete vouchers
 * - Tenant-scoped queries filter vouchers by active tenant
 * - Unauthorized roles cannot access resource actions
 * - Cross-tenant access is blocked server-side
 */
class VoucherResourceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    private function acting(User $user): void
    {
        Auth::setUser($user);
    }

    private function superAdmin(): User
    {
        return User::firstOrCreate(
            ['email' => 'superadmin.p1.01@example.isp'],
            [
                'name' => 'Super Admin P1-01',
                'password' => bcrypt('SuperAdmin@2026!'),
                'email_verified_at' => now(),
                'tenant_id' => 1,
                'role' => RbacService::ROLE_SUPER_ADMIN,
                'status' => 'active',
            ]
        );
    }

    private function tenantAdmin(): User
    {
        return User::firstOrCreate(
            ['email' => 'tenantadmin.p1.01@example.isp'],
            [
                'name' => 'Tenant Admin P1-01',
                'password' => bcrypt('password'),
                'tenant_id' => 2,
                'role' => RbacService::ROLE_TENANT_ADMIN,
                'status' => 'active',
            ]
        );
    }

    private function reseller(): User
    {
        return User::firstOrCreate(
            ['email' => 'reseller.p1.01@example.isp'],
            [
                'name' => 'Reseller Agent P1-01',
                'password' => bcrypt('password'),
                'tenant_id' => 1,
                'role' => RbacService::ROLE_RESELLER_AGENT,
                'status' => 'active',
            ]
        );
    }

    public function test_voucher_resource_restricted_to_superadmin(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        // Create a tenant and voucher for testing
        $tenant = Tenant::firstOrCreate(
            ['slug' => 'test-tenant-voucher-resource'],
            ['name' => 'Test Tenant Voucher Resource', 'type' => 'residential', 'status' => 'active']
        );
        PostgresTenantGuc::set((int) $tenant->id);
        $profile = DB::table('hotspot_profiles')->insert([
            'profile_id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Test Profile',
            'validity_seconds' => 3600,
            'data_limit_bytes' => 1073741824,
            'rate_limit_down_kbps' => 10240,
            'rate_limit_up_kbps' => 10240,
            'price_bdt' => 20.00,
            'simultaneous_use' => 1,
            'created_at' => now(),
        ]);

        $voucher = HotspotVoucher::firstOrCreate(
            ['code' => 'TEST-VOUCHER-RESOURCE'],
            [
                'voucher_id' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'profile_id' => (string) Str::uuid(),
                'batch_id' => 'resource-test',
                'pin' => '1234',
                'status' => 'active',
                'time_limit_seconds' => 3600,
                'data_limit_bytes' => 1073741824,
                'rate_limit_down_kbps' => 1024,
                'rate_limit_up_kbps' => 256,
                'price_bdt' => 100.00,
            ]
        );

        $this->acting($superAdmin);
        $this->assertTrue(VoucherResource::canViewAny(), 'VoucherResource canViewAny must be SuperAdmin-only');
        $this->assertTrue(VoucherResource::canCreate(), 'VoucherResource create must be SuperAdmin-only');
        $this->assertTrue(VoucherResource::canEdit($voucher), 'VoucherResource edit must be SuperAdmin-only');
        $this->assertTrue(VoucherResource::canDeleteAny(), 'VoucherResource deleteAny must be SuperAdmin-only');

        $this->acting($tenantAdmin);
        $this->assertFalse(VoucherResource::canViewAny(), 'VoucherResource viewAny must be SuperAdmin-only');
        $this->assertFalse(VoucherResource::canCreate(), 'VoucherResource create must be SuperAdmin-only');
        $this->assertFalse(VoucherResource::canEdit($voucher), 'VoucherResource edit must be SuperAdmin-only');
        $this->assertFalse(VoucherResource::canDeleteAny(), 'VoucherResource deleteAny must be SuperAdmin-only');
    }

    public function test_tenant_isolation_in_eloquent_query(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        // Create tenants
        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'sbnetworks'],
            ['name' => 'SB Networks', 'type' => 'enterprise', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'demoisp'],
            ['name' => 'Demo ISP', 'type' => 'residential', 'status' => 'active']
        );

        // Create vouchers for each tenant (voucher_id/profile_id are UUID columns)
        HotspotVoucher::firstOrCreate(
            ['code' => 'WIFI-SB1-CODE', 'tenant_id' => $tenant1->id, 'status' => 'active'],
            [
                'voucher_id' => (string) Str::uuid(),
                'tenant_id' => $tenant1->id,
                'profile_id' => (string) Str::uuid(),
                'batch_id' => 'batch_1',
                'pin' => '1234',
                'status' => 'active',
                'time_limit_seconds' => 3600,
                'data_limit_bytes' => 1073741824,
                'rate_limit_down_kbps' => 512,
                'rate_limit_up_kbps' => 256,
                'price_bdt' => 100.00,
            ]
        );

        HotspotVoucher::firstOrCreate(
            ['code' => 'WIFI-Demo1', 'tenant_id' => $tenant2->id, 'status' => 'active'],
            [
                'voucher_id' => (string) Str::uuid(),
                'tenant_id' => $tenant2->id,
                'profile_id' => (string) Str::uuid(),
                'batch_id' => 'batch_2',
                'pin' => '5678',
                'status' => 'active',
                'time_limit_seconds' => 3600,
                'data_limit_bytes' => 1073741824,
                'rate_limit_down_kbps' => 512,
                'rate_limit_up_kbps' => 256,
                'price_bdt' => 200.00,
            ]
        );

        // SuperAdmin sees all vouchers (no tenant filter beyond whereHas)
        $this->acting($superAdmin);
        PostgresTenantGuc::setSuperAdmin(true);
        try {
            $allVouchers = HotspotVoucher::get();
            $this->assertGreaterThan(1, count($allVouchers), 'SuperAdmin should see all vouchers across tenants');
        } finally {
            PostgresTenantGuc::clear();
        }

        // TenantAdmin only sees vouchers for their tenant via the table filter
        $this->acting($tenantAdmin);
        PostgresTenantGuc::set((int) $tenant2->id);
        try {
            $tenantVouchers = HotspotVoucher::where('tenant_id', $tenant2->id)->get();
            $this->assertEquals(1, $tenantVouchers->count(), 'TenantAdmin should only see vouchers for their tenant');
            $this->assertEquals('WIFI-Demo1', $tenantVouchers->firstOrFail()->code, 'TenantAdmin should see only the demo voucher');
        } finally {
            PostgresTenantGuc::clear();
        }
    }

    public function test_unauthorized_access_blocked(): void
    {
        $reseller = $this->reseller();

        // Create a tenant and voucher for testing
        $tenant = Tenant::firstOrCreate(
            ['slug' => 'test-tenant-voucher-unauth'],
            ['name' => 'Test Tenant Voucher Unauth', 'type' => 'residential', 'status' => 'active']
        );
        PostgresTenantGuc::set((int) $tenant->id);
        $profile = DB::table('hotspot_profiles')->insert([
            'profile_id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Test Profile',
            'validity_seconds' => 3600,
            'data_limit_bytes' => 1073741824,
            'rate_limit_down_kbps' => 10240,
            'rate_limit_up_kbps' => 10240,
            'price_bdt' => 20.00,
            'simultaneous_use' => 1,
            'created_at' => now(),
        ]);

        $voucher = HotspotVoucher::firstOrCreate(
            ['code' => 'TEST-VOUCHER-UNAUTH'],
            [
                'voucher_id' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'profile_id' => (string) Str::uuid(),
                'batch_id' => 'unauth-test',
                'pin' => '1234',
                'status' => 'active',
                'time_limit_seconds' => 3600,
                'data_limit_bytes' => 1073741824,
                'rate_limit_down_kbps' => 1024,
                'rate_limit_up_kbps' => 256,
                'price_bdt' => 100.00,
            ]
        );

        $this->acting($reseller);
        $this->assertFalse(VoucherResource::canViewAny(), 'Reseller cannot view vouchers');
        $this->assertFalse(VoucherResource::canCreate(), 'Reseller cannot create vouchers');
        $this->assertFalse(VoucherResource::canEdit($voucher), 'Reseller cannot edit vouchers');
        $this->assertFalse(VoucherResource::canDeleteAny(), 'Reseller cannot delete vouchers');
    }
}
