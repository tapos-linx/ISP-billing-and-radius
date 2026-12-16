<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\IpAssignmentHistory;
use App\Models\IpPool;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Support\Str;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * P0-3: IPAM Negative Tenant-Isolation Tests
 * Proves that tenants cannot access or mutate IPAM data outside their assigned tenant scope.
 * These are "negative" tests — they verify that cross-tenant access is blocked (403/404).
 */
class IpamTenantIsolationTest extends TestCase
{
    use AuthenticatesApiUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders($this->apiAuthHeaders(RbacService::ROLE_RESELLER_AGENT));
    }

    protected function apiAuthHeaders(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    /**
     * P0-3-1: Reseller cannot view IP pools from another tenant.
     */
    public function test_reseller_cannot_view_other_tenant_ip_pools(): void
    {
        // Tenant 3 (Dhanmondi) has IP pools; Reseller (tenant 2) should not see them
        $response = $this->getJson('/api/v1/network/ipam/pools');

        $response->assertStatus(200);
        $pools = $response->json('pools') ?? [];

        foreach ($pools as $pool) {
            $this->assertEquals(2, $pool['tenant_id'], 'Reseller should only see own tenant IP pools');
        }
    }

    /**
     * P0-3-2: Reseller cannot allocate IPs from another tenant's pool.
     */
    public function test_reseller_cannot_allocate_ip_from_other_tenant_pool(): void
    {
        // First, create an IP pool for tenant 3
        $pool3 = IpPool::withoutGlobalScopes()->create([
            'tenant_id' => 3,
            'pool_name' => 'dhanmondi_pool',
            'subnet_cidr' => '192.168.100.0/24',
        ]);

        // Reseller (tenant 2) tries to allocate from tenant 3's pool
        $response = $this->withHeaders($this->apiAuthHeaders(RbacService::ROLE_RESELLER_AGENT))
            ->postJson("/api/v1/network/ipam/allocate?pool_id={$pool3->id}&subscriber_id={$this->generateSubscriberId()}&tenant_id=2");

        // Should be forbidden or not find the pool accessible to tenant 2
        $this->assertTrue(
            in_array($response->status(), [403, 404, 422], true),
            "Expected 403/404/422 for cross-tenant IP allocation, got {$response->status()}: {$response->json()}"
        );
    }

    /**
     * P0-3-3: Reseller cannot create IP assignments for another tenant's subscriber.
     */
    public function test_reseller_cannot_create_ip_assignment_for_other_tenant(): void
    {
        // Create a subscriber in tenant 3
        $subId3 = $this->generateSubscriberId();
        Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $subId3,
            'tenant_id' => 3,
            'username' => 'dhanmondi_target_sub'.time(),
            'bandwidth_profile' => '10M/10M',
            'status' => 'active',
        ]);

        // Reseller (tenant 2) tries to create IP assignment for tenant 3's subscriber
        $response = $this->withHeaders($this->apiAuthHeaders(RbacService::ROLE_RESELLER_AGENT))
            ->postJson('/api/v1/network/ipam/assignment', [
                'subscriber_id' => $subId3,
                'tenant_id' => 3,
                'framed_ip' => '10.10.10.50',
                'status' => 'allocated',
            ]);

        // Should be forbidden - cross-tenant assignment
        $this->assertTrue(
            in_array($response->status(), [403, 404, 422], true),
            "Expected 403/404/422 for cross-tenant IP assignment, got {$response->status()}: {$response->json()}"
        );
    }

    /**
     * P0-3-4: Reseller cannot view another tenant's IP assignments.
     */
    public function test_reseller_cannot_view_other_tenant_ip_assignments(): void
    {
        // Create an IP assignment for tenant 3
        $assignment3 = IpAssignmentHistory::withoutGlobalScopes()->create([
            'tenant_id' => 3,
            'subscriber_id' => $this->generateSubscriberId(),
            'framed_ip' => '10.10.10.50',
            'status' => 'allocated',
        ]);

        // Reseller (tenant 2) tries to view IP assignments
        $response = $this->withHeaders($this->apiAuthHeaders(RbacService::ROLE_RESELLER_AGENT))
            ->getJson('/api/v1/network/ipam/assignments');

        $response->assertStatus(200);
        $assignments = $response->json('data') ?? [];

        // Should only see tenant 2's assignments, not tenant 3's
        foreach ($assignments as $assignment) {
            $this->assertEquals(2, $assignment['tenant_id'], 'Reseller should not see tenant 3 IP assignments');
        }
    }

    /**
     * P0-3-5: Reseller cannot release another tenant's IP assignments.
     */
    public function test_reseller_cannot_release_other_tenant_ip_assignment(): void
    {
        // Create an IP assignment for tenant 3
        $assignment3 = IpAssignmentHistory::withoutGlobalScopes()->create([
            'tenant_id' => 3,
            'subscriber_id' => $this->generateSubscriberId(),
            'framed_ip' => '10.10.10.50',
            'status' => 'allocated',
        ]);

        // Reseller (tenant 2) tries to release tenant 3's assignment
        $response = $this->withHeaders($this->apiAuthHeaders(RbacService::ROLE_RESELLER_AGENT))
            ->postJson("/api/v1/network/ipam/release?ip={$assignment3->framed_ip}");

        // Should be forbidden
        $this->assertTrue(
            in_array($response->status(), [403, 404], true),
            "Expected 403/404 for releasing another tenant's IP, got {$response->status()}: {$response->json()}"
        );
    }

    /**
     * P0-3-6: Billing clerk has no IPAM access whatsoever.
     */
    public function test_billing_clerk_no_ipam_access(): void
    {
        $response = $this->withHeaders($this->apiAuthHeaders(RbacService::ROLE_BILLING_CLERK))
            ->getJson('/api/v1/network/ipam/pools');

        // Billing clerk should get forbidden or not found
        $this->assertTrue(
            in_array($response->status(), [403, 404], true),
            "Expected 403/404 for billing clerk IPAM access, got {$response->status()}: {$response->json()}"
        );
    }

    /**
     * P0-3-7: Direct Eloquent query without tenant scope leaks cross-tenant data.
     * This tests that the TenantScope global scope properly filters IP pools.
     */
    public function test_eloquent_ip_pool_tenant_scope_no_leak(): void
    {
        // Set tenant context to tenant 2 (reseller)
        $app = app();
        $tenantContext = $app->make(TenantContext::class);
        $tenantContext->setTenantId(2);
        $tenantContext->setSuperAdmin(false);

        // Query IP pools - should only return tenant 2's pools
        $pools = IpPool::all();

        foreach ($pools as $pool) {
            $this->assertEquals(2, $pool->tenant_id, 'Tenant scope should filter IP pools to current tenant only');
        }
    }

    private function generateSubscriberId(): string
    {
        return ''.Str::random(4).Str::random(4).Str::random(4).Str::random(4);
    }
}
