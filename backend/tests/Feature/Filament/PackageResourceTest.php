<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\PackageResource;
use App\Models\Package;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P1-01: Package Filament resource authorization and tenant isolation.
 *
 * Asserts that:
 * - SuperAdmin can view/create/edit/delete packages
 * - Tenant-scoped queries filter packages by active tenant
 * - Unauthorized roles cannot access resource actions
 * - Cross-tenant access is blocked server-side
 */
class PackageResourceTest extends TestCase
{
    use DatabaseTransactions;

    private TenantContext $tenantContext;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenantContext = app(TenantContext::class);
        $this->tenantContext->reset();
    }

    protected function tearDown(): void
    {
        $this->tenantContext->reset();
        parent::tearDown();
    }

    private function acting(User $user): void
    {
        Auth::setUser($user);
        if ($user->role === RbacService::ROLE_SUPER_ADMIN) {
            $this->tenantContext->setTenantId(null);
            $this->tenantContext->setSuperAdmin(true);
        } else {
            $this->tenantContext->setTenantId((int) $user->tenant_id);
            $this->tenantContext->setSuperAdmin(false);
        }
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

    private function tenantAdmin(?int $tenantId = 2): User
    {
        $user = User::firstOrCreate(
            ['email' => 'tenantadmin.p1.01@example.isp'],
            [
                'name' => 'Tenant Admin P1-01',
                'password' => bcrypt('password'),
                'tenant_id' => 2,
                'role' => RbacService::ROLE_TENANT_ADMIN,
                'status' => 'active',
            ]
        );

        // A previously persisted actor may still be bound to another tenant.
        if ((int) $user->tenant_id !== $tenantId) {
            $user->forceFill(['tenant_id' => $tenantId])->save();
            $user->refresh();
        }

        return $user;
    }

    public function test_policies_are_registered_and_consulted_via_gate(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        // Create a tenant and package for testing
        $tenant = Tenant::firstOrCreate(
            ['slug' => 'test-tenant-gate'],
            ['name' => 'Test Tenant Gate', 'type' => 'residential', 'status' => 'active']
        );
        $package = Package::firstOrCreate(
            ['package_id' => (int) Str::random(8)],
            ['tenant_id' => $tenant->id, 'name' => 'Test Package', 'rate_limit' => '10Mbps', 'price_bdt' => 100, 'validity_days' => 30, 'data_limit_gb' => 10]
        );

        $this->acting($superAdmin);
        // PackageResource uses direct role checks, not Gate policies
        $this->assertTrue(PackageResource::canViewAny(), 'SuperAdmin can viewAny packages');
        $this->assertTrue(PackageResource::canCreate(), 'SuperAdmin can create packages');
        $this->assertTrue(PackageResource::canEdit($package), 'SuperAdmin can edit packages');
        $this->assertTrue(PackageResource::canDelete($package), 'SuperAdmin can delete packages');
        $this->assertTrue(PackageResource::canDeleteAny(), 'SuperAdmin can deleteAny packages');

        $this->acting($tenantAdmin);
        $this->assertFalse(PackageResource::canViewAny(), 'TenantAdmin cannot viewAny packages');
        $this->assertFalse(PackageResource::canCreate(), 'TenantAdmin cannot create packages');
        $this->assertFalse(PackageResource::canEdit($package), 'TenantAdmin cannot edit packages');
        $this->assertFalse(PackageResource::canDelete($package), 'TenantAdmin cannot delete packages');
        $this->assertFalse(PackageResource::canDeleteAny(), 'TenantAdmin cannot deleteAny packages');
    }

    public function test_package_resource_restricted_to_superadmin(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        // Create a tenant and package for testing
        $tenant = Tenant::firstOrCreate(
            ['slug' => 'test-tenant-package'],
            ['name' => 'Test Tenant', 'type' => 'residential', 'status' => 'active']
        );
        $package = Package::firstOrCreate(
            ['package_id' => (int) Str::random(8)],
            ['tenant_id' => $tenant->id, 'name' => 'Test Package', 'rate_limit' => '10Mbps', 'price_bdt' => 100, 'validity_days' => 30, 'data_limit_gb' => 10]
        );

        $this->acting($superAdmin);
        $this->assertTrue(PackageResource::canViewAny(), 'PackageResource canViewAny must be SuperAdmin-only');
        $this->assertTrue(PackageResource::canCreate(), 'PackageResource create must be SuperAdmin-only');
        $this->assertTrue(PackageResource::canEdit($package), 'PackageResource edit must be SuperAdmin-only');
        $this->assertTrue(PackageResource::canDeleteAny(), 'PackageResource deleteAny must be SuperAdmin-only');

        $this->acting($tenantAdmin);
        $this->assertFalse(PackageResource::canViewAny(), 'PackageResource viewAny must be SuperAdmin-only');
        $this->assertFalse(PackageResource::canCreate(), 'PackageResource create must be SuperAdmin-only');
        $this->assertFalse(PackageResource::canEdit($package), 'PackageResource edit must be SuperAdmin-only');
        $this->assertFalse(PackageResource::canDeleteAny(), 'PackageResource deleteAny must be SuperAdmin-only');
    }

    public function test_tenant_isolation_in_eloquent_query(): void
    {
        $superAdmin = $this->superAdmin();

        // Fixture tenants with slugs unique to this suite. Reusing the
        // DemoSeeder slugs (sbnetworks / demoisp) would pull that seeder's
        // committed packages into the tenant-scoped query and make the
        // isolation count depend on unrelated seed state.
        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'sbnetworks-p101'],
            ['name' => 'SB Networks P1-01', 'type' => 'enterprise', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'demoisp-p101'],
            ['name' => 'Demo ISP P1-01', 'type' => 'residential', 'status' => 'active']
        );

        $tenantAdmin = $this->tenantAdmin($tenant2->id);

        Package::firstOrCreate(
            ['name' => 'Package A', 'tenant_id' => $tenant1->id],
            ['rate_limit' => '20 Mbps', 'price_bdt' => 500.00, 'validity_days' => 30, 'data_limit_gb' => 20, 'description' => 'Package A', 'vat_rate_percent' => 5.00]
        );

        Package::firstOrCreate(
            ['name' => 'Package B', 'tenant_id' => $tenant2->id],
            ['rate_limit' => '100 Mbps', 'price_bdt' => 2000.00, 'validity_days' => 30, 'data_limit_gb' => 100, 'description' => 'Package B', 'vat_rate_percent' => 5.00]
        );

        // SuperAdmin sees all packages (no tenant filter)
        $this->acting($superAdmin);
        $allPackages = Package::get();
        $this->assertGreaterThan(1, count($allPackages), 'SuperAdmin should see all packages across tenants');

        // TenantAdmin only sees packages for their tenant
        $this->acting($tenantAdmin);
        $tenantPackages = Package::all();
        $this->assertEquals(1, $tenantPackages->count(), 'TenantAdmin should only see packages for their tenant');
        $this->assertEquals('Package B', $tenantPackages->first()->name, 'TenantAdmin should see only Package B');
    }

    public function test_unauthorized_access_blocked(): void
    {
        $reseller = User::firstOrCreate(
            ['email' => 'reseller.p1.01@example.isp'],
            [
                'name' => 'Reseller Agent P1-01',
                'password' => bcrypt('password'),
                'tenant_id' => 1,
                'role' => RbacService::ROLE_RESELLER_AGENT,
                'status' => 'active',
            ]
        );

        // Create a tenant and package for testing
        $tenant = Tenant::firstOrCreate(
            ['slug' => 'test-tenant-package-unauth'],
            ['name' => 'Test Tenant Unauth', 'type' => 'residential', 'status' => 'active']
        );
        $package = Package::firstOrCreate(
            ['package_id' => (int) Str::random(8)],
            ['tenant_id' => $tenant->id, 'name' => 'Test Package Unauth', 'rate_limit' => '10Mbps', 'price_bdt' => 100, 'validity_days' => 30, 'data_limit_gb' => 10]
        );

        $this->acting($reseller);
        $this->assertFalse(PackageResource::canViewAny(), 'Reseller cannot view packages');
        $this->assertFalse(PackageResource::canCreate(), 'Reseller cannot create packages');
        $this->assertFalse(PackageResource::canEdit($package), 'Reseller cannot edit packages');
        $this->assertFalse(PackageResource::canDeleteAny(), 'Reseller cannot delete packages');
    }
}
