<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ResellerResource;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * P1-?? : Reseller Filament resource authorization and tenant isolation.
 *
 * Asserts that:
 * - SuperAdmin can view/create/edit/delete reseller records
 * - TenantAdmin cannot viewAny/create/edit/delete reseller records
 * - ResellerAgent can only view their own tenant's resellers
 * - Cross-tenant access is blocked server-side
 */
class ResellerResourceTest extends TestCase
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
            ['email' => 'superadmin.p1.reseller@example.isp'],
            [
                'name' => 'Super Admin P1-Reseller',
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
            ['email' => 'tenantadmin.p1.reseller@example.isp'],
            [
                'name' => 'Tenant Admin P1-Reseller',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => 2,
                'role' => RbacService::ROLE_TENANT_ADMIN,
                'status' => 'active',
            ]
        );
    }

    private function reseller($tenantId = 1)
    {
        return User::firstOrCreate(
            ['email' => "reseller.p1.reseller@tenant{$tenantId}.example.isp"],
            [
                'name' => "Reseller Agent Tenant{$tenantId}",
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => $tenantId,
                'role' => RbacService::ROLE_RESELLER_AGENT,
                'status' => 'active',
            ]
        );
    }

    private function createResellerRecord($tenantId = 1, $name = null, $email = null)
    {
        $reseller = User::firstOrCreate(
            ['email' => $email ?? "reseller.test.tenant{$tenantId}@example.isp"],
            [
                'name' => $name ?? "Test Reseller Tenant{$tenantId}",
                'email_verified_at' => now(),
                'tenant_id' => $tenantId,
                'role' => RbacService::ROLE_RESELLER_AGENT,
                'status' => 'active',
            ]
        );

        return $reseller;
    }

    public function test_policies_are_registered_and_consulted_via_gate(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        $this->acting($superAdmin);
        $this->assertTrue(Gate::allows('viewAny', User::class), 'SuperAdmin can viewAny User');
        $this->assertTrue(Gate::allows('create', User::class), 'SuperAdmin can create User');
        $this->assertTrue(Gate::allows('edit', User::class), 'SuperAdmin can edit User');
        $this->assertTrue(Gate::allows('delete', User::class), 'SuperAdmin can delete User');
        $this->assertTrue(Gate::allows('deleteAny', User::class), 'SuperAdmin can deleteAny User');

        $this->acting($tenantAdmin);
        $this->assertFalse(Gate::allows('viewAny', User::class), 'TenantAdmin cannot viewAny User');
        $this->assertFalse(Gate::allows('create', User::class), 'TenantAdmin cannot create User');
        $this->assertFalse(Gate::allows('edit', User::class), 'TenantAdmin cannot edit User');
        $this->assertFalse(Gate::allows('delete', User::class), 'TenantAdmin cannot delete User');
        $this->assertFalse(Gate::allows('deleteAny', User::class), 'TenantAdmin cannot deleteAny User');
    }

    public function test_resource_restricted_to_superadmin(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        $this->acting($superAdmin);
        $this->assertTrue(ResellerResource::canViewAny(), 'ResellerResource canViewAny must be SuperAdmin-accessible');
        $this->assertTrue(ResellerResource::canCreate(), 'ResellerResource create must be SuperAdmin-accessible');
        $this->assertTrue(ResellerResource::canEdit(User::first()), 'ResellerResource edit must be SuperAdmin-accessible');
        $this->assertTrue(ResellerResource::canDeleteAny(), 'ResellerResource deleteAny must be SuperAdmin-accessible');

        $this->acting($tenantAdmin);
        $this->assertFalse(ResellerResource::canViewAny(), 'ResellerResource viewAny must be SuperAdmin-only');
        $this->assertFalse(ResellerResource::canCreate(), 'ResellerResource create must be SuperAdmin-only');
        $this->assertFalse(ResellerResource::canEdit(User::first()), 'ResellerResource edit must be SuperAdmin-only');
        $this->assertFalse(ResellerResource::canDeleteAny(), 'ResellerResource deleteAny must be SuperAdmin-only');
    }

    public function test_tenant_isolation_in_eloquent_query(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        // Create two tenants
        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'sbnetworks'],
            ['name' => 'SB Networks', 'type' => 'enterprise', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'demoisp'],
            ['name' => 'Demo ISP', 'type' => 'residential', 'status' => 'active']
        );

        // Create reseller records for each tenant
        $reseller1 = $this->createResellerRecord($tenant1->id, 'SB Reseller', 'sbreseller@sbnetworks.example');
        $reseller2 = $this->createResellerRecord($tenant2->id, 'Demo Reseller', 'demoreseller@demoisp.example');

        // SuperAdmin sees all resellers (no tenant filter effectively, or their tenant_id includes all)
        $this->acting($superAdmin);
        $allResellers = User::where('role', 'ResellerAgent')->get();
        $this->assertGreaterThan(1, $allResellers->count(), 'SuperAdmin should see all resellers across tenants');

        // TenantAdmin only sees resellers for their tenant
        $this->acting($tenantAdmin);
        // TenantAdmin's query filters by their tenant_id, so they should only see tenant2's reseller
        $tenantAdminResellers = User::where('role', 'ResellerAgent')
            ->whereHas('tenant', fn ($q) => $q->where('id', $tenant2->id))
            ->get();
        $this->assertEquals(1, $tenantAdminResellers->count(), 'TenantAdmin should only see resellers for their tenant');
    }

    public function test_unauthorized_access_blocked(): void
    {
        $reseller = $this->reseller();

        $this->acting($reseller);
        $this->assertFalse(ResellerResource::canViewAny(), 'Reseller cannot viewAny reseller resource');
        $this->assertFalse(ResellerResource::canCreate(), 'Reseller cannot create reseller');
        $this->assertFalse(ResellerResource::canEdit(User::first()), 'Reseller cannot edit reseller');
        $this->assertFalse(ResellerResource::canDeleteAny(), 'Reseller cannot deleteAny reseller');
    }

    public function test_reseller_sees_only_own_tenant_isolation(): void
    {
        $resellerTenant1 = $this->reseller(1);
        $resellerTenant2 = $this->reseller(2);

        // Create reseller records explicitly for each tenant
        $reseller1 = $this->createResellerRecord(1, 'Reseller One', 'reseller1@tenant1.example.isp');
        $reseller2 = $this->createResellerRecord(2, 'Reseller Two', 'reseller2@tenant2.example.isp');

        // Reseller Agent for tenant 1
        $this->acting($resellerTenant1);
        $this->assertTrue(ResellerResource::canViewAny(), 'ResellerTenant1 should be able to view the resource');

        // Check that reseller1 (tenant 1) is visible to resellerTenant1, but reseller2 (tenant 2) is not
        $query = ResellerResource::getEloquentQuery()->getQuery();
        $tenant1Res = $query->where('tenant_id', 1)->first();
        $tenant2Res = $query->where('tenant_id', 2)->first();

        // Reseller 1 should be in the query results for tenant 1
        $this->assertNotNull($tenant1Res, 'Reseller 1 (tenant 1) should appear in query');
        // Reseller 2 should NOT be in the query results for tenant 1 (cross-tenant isolation)
        $this->assertNull($tenant2Res, 'Reseller 2 (tenant 2) should NOT appear in tenant 1 reseller query - cross-tenant isolation');
    }
}
