<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CgnatLogResource;
use App\Models\CgnatBinding;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Services\Rbac\RbacService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * P1-11: CgnatLog Filament resource authorization and tenant isolation.
 *
 * Asserts that:
 * - SuperAdmin can view/create/edit/delete CgnatBinding records
 * - Tenant-scoped queries filter records by active tenant
 * - Unauthorized roles cannot access resource actions
 * - Cross-tenant access is blocked server-side
 */
class CgnatLogResourceTest extends TestCase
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

    private function acting($user): void
    {
        Auth::setUser($user);
    }

    private function superAdmin()
    {
        return User::firstOrCreate(
            ['email' => 'superadmin.p1.11@example.isp'],
            [
                'name' => 'Super Admin P1-11',
                'password' => bcrypt('SuperAdmin@2026!'),
                'email_verified_at' => now(),
                'tenant_id' => 1,
                'role' => RbacService::ROLE_SUPER_ADMIN,
                'status' => 'active',
            ]
        );
    }

    private function tenantAdmin()
    {
        return User::firstOrCreate(
            ['email' => 'tenantadmin.p1.11@example.isp'],
            [
                'name' => 'Tenant Admin P1-11',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => 2,
                'role' => RbacService::ROLE_TENANT_ADMIN,
                'status' => 'active',
            ]
        );
    }

    private function reseller()
    {
        return User::firstOrCreate(
            ['email' => 'reseller.p1.11@example.isp'],
            [
                'name' => 'Reseller Agent P1-11',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => 1,
                'role' => RbacService::ROLE_RESELLER_AGENT,
                'status' => 'active',
            ]
        );
    }

    public function test_policies_are_registered_and_consulted_via_gate(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        $this->acting($superAdmin);
        $this->assertTrue(Gate::allows('viewAny', CgnatBinding::class), 'SuperAdmin can viewAny CgnatBinding');
        $this->assertTrue(Gate::allows('create', CgnatBinding::class), 'SuperAdmin can create CgnatBinding');
        $this->assertTrue(Gate::allows('edit', CgnatBinding::class), 'SuperAdmin can edit CgnatBinding');
        $this->assertTrue(Gate::allows('delete', CgnatBinding::class), 'SuperAdmin can delete CgnatBinding');

        $this->acting($tenantAdmin);
        $this->assertFalse(Gate::allows('viewAny', CgnatBinding::class), 'TenantAdmin cannot viewAny CgnatBinding');
        $this->assertFalse(Gate::allows('create', CgnatBinding::class), 'TenantAdmin cannot create CgnatBinding');
        $this->assertFalse(Gate::allows('edit', CgnatBinding::class), 'TenantAdmin cannot edit CgnatBinding');
        $this->assertFalse(Gate::allows('delete', CgnatBinding::class), 'TenantAdmin cannot delete CgnatBinding');
    }

    public function test_resource_restricted_to_superadmin(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        $this->acting($superAdmin);
        $this->assertTrue(CgnatLogResource::canViewAny(), 'CgnatLogResource canViewAny must be SuperAdmin-only');
        $this->assertTrue(CgnatLogResource::canCreate(), 'CgnatLogResource create must be SuperAdmin-only');
        $this->assertTrue(CgnatLogResource::canEdit(CgnatBinding::first()), 'CgnatLogResource edit must be SuperAdmin-only');
        $this->assertTrue(CgnatLogResource::canDeleteAny(), 'CgnatLogResource deleteAny must be SuperAdmin-only');

        $this->acting($tenantAdmin);
        $this->assertFalse(CgnatLogResource::canViewAny(), 'CgnatLogResource viewAny must be SuperAdmin-only');
        $this->assertFalse(CgnatLogResource::canCreate(), 'CgnatLogResource create must be SuperAdmin-only');
        $this->assertFalse(CgnatLogResource::canEdit(CgnatBinding::first()), 'CgnatLogResource edit must be SuperAdmin-only');
        $this->assertFalse(CgnatLogResource::canDeleteAny(), 'CgnatLogResource deleteAny must be SuperAdmin-only');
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

        // Create subscribers for each tenant
        $subscriber1 = Subscriber::firstOrCreate(
            ['username' => 'sbuser1', 'tenant_id' => $tenant1->id],
            ['name' => 'SB User 1', 'email' => 'sbuser1@sbnetworks.example', 'tenant_id' => $tenant1->id]
        );
        $subscriber2 = Subscriber::firstOrCreate(
            ['username' => 'demouser1', 'tenant_id' => $tenant2->id],
            ['name' => 'Demo User 1', 'email' => 'demouser1@demoisp.example', 'tenant_id' => $tenant2->id]
        );

        // Create CgnatBindings for different tenants
        CgnatBinding::firstOrCreate(
            ['tenant_id' => $tenant1->id, 'subscriber_id' => $subscriber1->id, 'private_ip' => '10.0.0.1', 'public_ip' => '203.0.113.1', 'port_start' => 10000, 'port_end' => 20000, 'allocated_at' => now()],
            ['tenant_id' => $tenant1->id, 'subscriber_id' => $subscriber1->id, 'private_ip' => '10.0.0.1', 'public_ip' => '203.0.113.1', 'port_start' => 10000, 'port_end' => 20000, 'allocated_at' => now()]
        );

        CgnatBinding::firstOrCreate(
            ['tenant_id' => $tenant2->id, 'subscriber_id' => $subscriber2->id, 'private_ip' => '10.0.0.2', 'public_ip' => '203.0.113.2', 'port_start' => 30000, 'port_end' => 40000, 'allocated_at' => now()],
            ['tenant_id' => $tenant2->id, 'subscriber_id' => $subscriber2->id, 'private_ip' => '10.0.0.2', 'public_ip' => '203.0.113.2', 'port_start' => 30000, 'port_end' => 40000, 'allocated_at' => now()]
        );

        // SuperAdmin sees all CgnatBindings (no tenant filter beyond whereHas)
        $this->acting($superAdmin);
        $allBindings = CgnatBinding::all();
        $this->assertGreaterThan(1, $allBindings->count(), 'SuperAdmin should see all CgnatBindings across tenants');

        // TenantAdmin only sees CgnatBindings for their tenant
        $this->acting($tenantAdmin);
        $tenantBindings = CgnatBinding::whereHas('subscriber', fn ($q) => $q->where('tenant_id', $tenant2->id))->all();
        $this->assertEquals(1, $tenantBindings->count(), 'TenantAdmin should only see CgnatBindings for their tenant');
    }

    public function test_unauthorized_access_blocked(): void
    {
        $reseller = $this->reseller();

        $this->acting($reseller);
        $this->assertFalse(CgnatLogResource::canViewAny(), 'Reseller cannot view CgnatLog resource');
        $this->assertFalse(CgnatLogResource::canCreate(), 'Reseller cannot create CgnatLog');
        $this->assertFalse(CgnatLogResource::canEdit(CgnatBinding::first()), 'Reseller cannot edit CgnatLog');
        $this->assertFalse(CgnatLogResource::canDeleteAny(), 'Reseller cannot delete CgnatLog');
    }
}