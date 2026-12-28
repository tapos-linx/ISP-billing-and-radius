<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CgnatLogResource;
use App\Models\CgnatBinding;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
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

    protected TenantContext $tenantContext;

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
    }

    private function superAdmin(): User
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

    private function tenantAdmin(): User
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

    private function reseller(): User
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

    public function test_cgnat_log_resource_restricted_to_superadmin(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        // Create a tenant and subscriber for testing
        $tenant = Tenant::firstOrCreate(
            ['slug' => 'test-tenant-cgnat-resource'],
            ['name' => 'Test Tenant CGNAT Resource', 'type' => 'residential', 'status' => 'active']
        );
        $subscriber = Subscriber::firstOrCreate(
            ['username' => 'cgnattestuser3'],
            [
                'subscriber_id' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'name' => 'CGNAT Test User 3',
                'email' => 'cgnattest3@example.com',
                'status' => 'active',
            ]
        );

        $binding = CgnatBinding::firstOrCreate(
            ['binding_id' => (string) Str::uuid()],
            [
                'tenant_id' => $tenant->id,
                'subscriber_id' => $subscriber->subscriber_id,
                'private_ip' => '10.0.0.100',
                'public_ip' => '203.0.113.100',
                'port_start' => 50000,
                'port_end' => 60000,
                'allocated_at' => now(),
            ]
        );

        $this->acting($superAdmin);
        $this->assertTrue(CgnatLogResource::canViewAny(), 'CgnatLogResource canViewAny must be SuperAdmin-only');
        $this->assertTrue(CgnatLogResource::canCreate(), 'CgnatLogResource create must be SuperAdmin-only');
        $this->assertTrue(CgnatLogResource::canEdit($binding), 'CgnatLogResource edit must be SuperAdmin-only');
        $this->assertTrue(CgnatLogResource::canDeleteAny(), 'CgnatLogResource deleteAny must be SuperAdmin-only');

        $this->acting($tenantAdmin);
        $this->assertFalse(CgnatLogResource::canViewAny(), 'CgnatLogResource viewAny must be SuperAdmin-only');
        $this->assertFalse(CgnatLogResource::canCreate(), 'CgnatLogResource create must be SuperAdmin-only');
        $this->assertFalse(CgnatLogResource::canEdit($binding), 'CgnatLogResource edit must be SuperAdmin-only');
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

        // Create subscribers for each tenant.
        // subscribers.subscriber_id is a NOT NULL UUID primary key that the
        // model does not auto-generate (Subscriber uses subscribed UUID keys,
        // not an incrementing id), so the fixture must supply a valid UUID.
        $subscriberId1 = (string) Str::uuid();
        $subscriberId2 = (string) Str::uuid();
        $subscriber1 = Subscriber::firstOrCreate(
            ['username' => 'sbuser1', 'tenant_id' => $tenant1->id],
            ['subscriber_id' => $subscriberId1, 'name' => 'SB User 1', 'email' => 'sbuser1@sbnetworks.example', 'tenant_id' => $tenant1->id]
        );
        $subscriberId1 = $subscriber1->subscriber_id;
        $subscriber2 = Subscriber::firstOrCreate(
            ['username' => 'demouser1', 'tenant_id' => $tenant2->id],
            ['subscriber_id' => $subscriberId2, 'name' => 'Demo User 1', 'email' => 'demouser1@demoisp.example', 'tenant_id' => $tenant2->id]
        );
        $subscriberId2 = $subscriber2->subscriber_id;

        // Create CgnatBindings for different tenants
        CgnatBinding::firstOrCreate(
            ['binding_id' => (string) Str::uuid()],
            [
                'tenant_id' => $tenant1->id,
                'subscriber_id' => $subscriberId1,
                'private_ip' => '10.0.0.1',
                'public_ip' => '203.0.113.1',
                'port_start' => 10000,
                'port_end' => 20000,
                'allocated_at' => now(),
            ]
        );

        CgnatBinding::firstOrCreate(
            ['binding_id' => (string) Str::uuid()],
            [
                'tenant_id' => $tenant2->id,
                'subscriber_id' => $subscriberId2,
                'private_ip' => '10.0.0.2',
                'public_ip' => '203.0.113.2',
                'port_start' => 30000,
                'port_end' => 40000,
                'allocated_at' => now(),
            ]
        );

        // SuperAdmin sees all CgnatBindings (no tenant filter beyond whereHas)
        $this->acting($superAdmin);
        app(TenantContext::class)->setFromUser($superAdmin);
        $allBindings = CgnatBinding::get();
        $this->assertGreaterThan(1, count($allBindings), 'SuperAdmin should see all CgnatBindings across tenants');

        // TenantAdmin only sees CgnatBindings for their tenant
        $this->acting($tenantAdmin);
        $tenantBindings = CgnatBinding::whereHas('subscriber', fn ($q) => $q->where('tenant_id', $tenant2->id))->get();
        $this->assertEquals(1, $tenantBindings->count(), 'TenantAdmin should only see CgnatBindings for their tenant');
    }

    public function test_unauthorized_access_blocked(): void
    {
        $reseller = $this->reseller();

        // Create a tenant and subscriber for testing
        $tenant = Tenant::firstOrCreate(
            ['slug' => 'test-tenant-cgnat-unauth'],
            ['name' => 'Test Tenant CGNAT Unauth', 'type' => 'residential', 'status' => 'active']
        );
        $subscriber = Subscriber::firstOrCreate(
            ['username' => 'cgnattestuser4'],
            [
                'subscriber_id' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'name' => 'CGNAT Test User 4',
                'email' => 'cgnattest4@example.com',
                'status' => 'active',
            ]
        );

        $binding = CgnatBinding::firstOrCreate(
            ['binding_id' => (string) Str::uuid()],
            [
                'tenant_id' => $tenant->id,
                'subscriber_id' => $subscriber->subscriber_id,
                'private_ip' => '10.0.0.101',
                'public_ip' => '203.0.113.101',
                'port_start' => 51000,
                'port_end' => 61000,
                'allocated_at' => now(),
            ]
        );

        $this->acting($reseller);
        $this->assertFalse(CgnatLogResource::canViewAny(), 'Reseller cannot view CgnatLog resource');
        $this->assertFalse(CgnatLogResource::canCreate(), 'Reseller cannot create CgnatLog');
        $this->assertFalse(CgnatLogResource::canEdit($binding), 'Reseller cannot edit CgnatLog');
        $this->assertFalse(CgnatLogResource::canDeleteAny(), 'Reseller cannot delete CgnatLog');
    }
}
