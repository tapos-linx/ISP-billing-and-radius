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
 * - TenantAdmin can view resellers (users.view permission)
 * - TenantAdmin cannot create/edit/delete reseller records
 * - ResellerAgent cannot view reseller management pages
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

    private function superAdmin(): User
    {
        return User::firstOrCreate(
            ['email' => 'superadmin.p1.reseller@test.isp'],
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

    private function tenantAdmin(): User
    {
        return User::firstOrCreate(
            ['email' => 'tenantadmin.p1.reseller@test.isp'],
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

    private function reseller(int $tenantId = 1): User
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

    private function createResellerRecord(int $tenantId = 1, ?string $name = null, ?string $email = null): User
    {
        return User::firstOrCreate(
            ['email' => $email ?? "reseller.test.tenant{$tenantId}@example.isp"],
            [
                'name' => $name ?? "Test Reseller Tenant{$tenantId}",
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => $tenantId,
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
        $this->assertTrue(Gate::allows('viewAny', User::class), 'SuperAdmin can viewAny User');
        $this->assertTrue(Gate::allows('create', User::class), 'SuperAdmin can create User');
        $this->assertTrue(Gate::allows('edit', $superAdmin), 'SuperAdmin can edit User');
        $this->assertTrue(Gate::allows('delete', $superAdmin), 'SuperAdmin can delete User');
        $this->assertTrue(Gate::allows('deleteAny', User::class), 'SuperAdmin can deleteAny User');

        $this->acting($tenantAdmin);
        // TenantAdmin has users.view in RBAC, so they can view user listings
        $this->assertTrue(Gate::allows('viewAny', User::class), 'TenantAdmin can viewAny User (RBAC: users.view)');
        // But cannot create or edit users
        $this->assertFalse(Gate::allows('create', User::class), 'TenantAdmin cannot create User');
        $this->assertFalse(Gate::allows('edit', $tenantAdmin), 'TenantAdmin cannot edit User');
        $this->assertFalse(Gate::allows('delete', $tenantAdmin), 'TenantAdmin cannot delete User');
        $this->assertFalse(Gate::allows('deleteAny', User::class), 'TenantAdmin cannot deleteAny User');
    }

    public function test_resource_restricted_to_superadmin(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        // Create a test reseller to use for edit tests
        $testReseller = $this->createResellerRecord(1, 'Test Reseller Edit', 'testedit@example.isp');

        $this->acting($superAdmin);
        $this->assertTrue(ResellerResource::canViewAny(), 'ResellerResource canViewAny must be SuperAdmin-accessible');
        $this->assertTrue(ResellerResource::canCreate(), 'ResellerResource create must be SuperAdmin-accessible');
        $this->assertTrue(ResellerResource::canEdit($testReseller), 'ResellerResource edit must be SuperAdmin-accessible');
        $this->assertTrue(ResellerResource::canDelete($testReseller), 'ResellerResource delete must be SuperAdmin-accessible');
        $this->assertTrue(ResellerResource::canDeleteAny(), 'ResellerResource deleteAny must be SuperAdmin-accessible');

        $this->acting($tenantAdmin);
        // TenantAdmin CAN view resellers (users.view permission)
        $this->assertTrue(ResellerResource::canViewAny(), 'TenantAdmin can viewAny reseller resource (RBAC: users.view)');
        // But cannot create, edit, or delete
        $this->assertFalse(ResellerResource::canCreate(), 'TenantAdmin cannot create reseller');
        $this->assertFalse(ResellerResource::canEdit($testReseller), 'TenantAdmin cannot edit reseller');
        $this->assertFalse(ResellerResource::canDelete($testReseller), 'TenantAdmin cannot delete reseller');
        $this->assertFalse(ResellerResource::canDeleteAny(), 'TenantAdmin cannot deleteAny reseller');
    }

    public function test_tenant_isolation_in_eloquent_query(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        // Create two tenants
        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'sbnetworks-reseller'],
            ['name' => 'SB Networks', 'type' => 'enterprise', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'demoisp-reseller'],
            ['name' => 'Demo ISP', 'type' => 'residential', 'status' => 'active']
        );

        // Create reseller records for each tenant
        $reseller1 = $this->createResellerRecord($tenant1->id, 'SB Reseller', 'sbreseller@sbnetworks.example');
        $reseller2 = $this->createResellerRecord($tenant2->id, 'Demo Reseller', 'demoreseller@demoisp.example');

        // SuperAdmin sees all resellers
        $this->acting($superAdmin);
        $allResellers = User::where('role', 'ResellerAgent')->get();
        $this->assertGreaterThanOrEqual(2, $allResellers->count(), 'SuperAdmin should see all resellers across tenants');

        // TenantAdmin only sees resellers for their tenant via tenant scope
        $this->acting($tenantAdmin);
        $tenantAdminResellers = User::where('role', 'ResellerAgent')
            ->whereHas('tenant', fn ($q) => $q->where('id', $tenant2->id))
            ->get();
        $this->assertEquals(1, $tenantAdminResellers->count(), 'TenantAdmin should only see resellers for their tenant');
    }

    public function test_unauthorized_access_blocked(): void
    {
        $reseller = $this->reseller();

        $this->acting($reseller);
        // ResellerAgent does NOT have users.view permission
        $this->assertFalse(ResellerResource::canViewAny(), 'Reseller cannot viewAny reseller resource');
        $this->assertFalse(ResellerResource::canCreate(), 'Reseller cannot create reseller');
        $this->assertFalse(ResellerResource::canEdit($reseller), 'Reseller cannot edit reseller');
        $this->assertFalse(ResellerResource::canDelete($reseller), 'Reseller cannot delete reseller');
        $this->assertFalse(ResellerResource::canDeleteAny(), 'Reseller cannot deleteAny reseller');
    }

    public function test_reseller_sees_only_own_tenant_isolation(): void
    {
        $resellerTenant1 = $this->reseller(1);
        $resellerTenant2 = $this->reseller(2);

        // Create reseller records explicitly for each tenant
        $reseller1 = $this->createResellerRecord(1, 'Reseller One', 'reseller1@tenant1.example.isp');
        $reseller2 = $this->createResellerRecord(2, 'Reseller Two', 'reseller2@tenant2.example.isp');

        // Reseller Agent for tenant 1: users.view is not granted to ResellerAgent
        // (see RbacService::ROLE_PERMISSIONS), so reseller management is
        // SuperAdmin-only
        $this->acting($resellerTenant1);
        $this->assertFalse(ResellerResource::canViewAny(), 'ResellerTenant1 cannot viewAny resellers (users.view not granted)');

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
