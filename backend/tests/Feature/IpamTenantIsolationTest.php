<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\IpAssignmentHistory;
use App\Models\IpPool;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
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
    use DatabaseTransactions;

    private int $tenant2Id;

    private int $tenant3Id;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();

        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'ipam-isolation-tenant-2'],
            [
                'name' => 'IPAM Isolation Tenant 2',
                'type' => 'reseller',
                'status' => 'active',
            ]
        );
        $tenant3 = Tenant::firstOrCreate(
            ['slug' => 'ipam-isolation-tenant-3'],
            [
                'name' => 'IPAM Isolation Tenant 3',
                'type' => 'reseller',
                'status' => 'active',
            ]
        );
        $this->tenant2Id = (int) $tenant2->id;
        $this->tenant3Id = (int) $tenant3->id;
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    /**
     * P0-3-1: Reseller cannot view IP pools from another tenant.
     */
    public function test_reseller_cannot_view_other_tenant_ip_pools(): void
    {
        // Seed pools in tenant 2 and tenant 3
        IpPool::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant2Id,
            'pool_name' => 'uttara_pool_'.Str::random(5),
            'subnet_cidr' => '192.168.101.0/24',
        ]);
        $pool3 = IpPool::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant3Id,
            'pool_name' => 'dhanmondi_pool_'.Str::random(5),
            'subnet_cidr' => '192.168.102.0/24',
        ]);

        // Tenant 2 reseller should only see tenant 2 IP pools
        $response = $this->withHeaders($this->apiAuthHeaders(RbacService::ROLE_RESELLER_AGENT, $this->tenant2Id))
            ->getJson('/api/v1/network/ipam/pools');

        $response->assertStatus(200);
        $pools = $response->json('pools') ?? [];

        $this->assertNotEmpty($pools);
        foreach ($pools as $pool) {
            $this->assertEquals($this->tenant2Id, (int) $pool['tenant_id'], 'Reseller should only see own tenant IP pools');
            $this->assertNotEquals($pool3->id, $pool['id']);
        }
    }

    /**
     * P0-3-2: Reseller cannot allocate IPs from another tenant's pool.
     */
    public function test_reseller_cannot_allocate_ip_from_other_tenant_pool(): void
    {
        $pool3 = IpPool::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant3Id,
            'pool_name' => 'dhanmondi_pool_'.Str::random(5),
            'subnet_cidr' => '192.168.100.0/24',
        ]);

        // Reseller (tenant 2) tries to allocate from tenant 3's pool
        $response = $this->withHeaders($this->apiAuthHeaders(RbacService::ROLE_RESELLER_AGENT, $this->tenant2Id))
            ->postJson("/api/v1/network/ipam/allocate?pool_id={$pool3->id}&subscriber_id={$this->generateSubscriberId()}&tenant_id={$this->tenant2Id}");

        $this->assertContains(
            $response->status(),
            [403, 404, 422],
            "Expected 403/404/422 for cross-tenant IP allocation, got {$response->status()}: ".json_encode($response->json())
        );
    }

    /**
     * P0-3-3: Reseller cannot create IP assignments for another tenant's subscriber.
     */
    public function test_reseller_cannot_create_ip_assignment_for_other_tenant(): void
    {
        $subId3 = $this->generateSubscriberId();
        Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $subId3,
            'tenant_id' => $this->tenant3Id,
            'username' => 'dhanmondi_target_sub_'.Str::lower(Str::random(6)),
            'email' => 'dhanmondi_'.Str::lower(Str::random(6)).'@example.isp',
            'full_name' => 'Dhanmondi Target Sub',
            'phone' => '+8801700000099',
            'status' => 'active',
            'billing_cycle_day' => 1,
        ]);

        // Reseller (tenant 2) tries to create IP assignment for tenant 3's subscriber
        $response = $this->withHeaders($this->apiAuthHeaders(RbacService::ROLE_RESELLER_AGENT, $this->tenant2Id))
            ->postJson('/api/v1/network/ipam/assignment', [
                'subscriber_id' => $subId3,
                'tenant_id' => $this->tenant3Id,
                'framed_ip' => '10.10.10.50',
            ]);

        $this->assertContains(
            $response->status(),
            [403, 404, 422],
            "Expected 403/404/422 for cross-tenant IP assignment, got {$response->status()}: ".json_encode($response->json())
        );
    }

    /**
     * P0-3-4: Reseller cannot view another tenant's IP assignments.
     */
    public function test_reseller_cannot_view_other_tenant_ip_assignments(): void
    {
        $assignment3 = IpAssignmentHistory::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant3Id,
            'subscriber_id' => $this->generateSubscriberId(),
            'framed_ip' => '10.10.10.50',
            'assigned_at' => now(),
        ]);

        // Reseller (tenant 2) views IP assignments
        $response = $this->withHeaders($this->apiAuthHeaders(RbacService::ROLE_RESELLER_AGENT, $this->tenant2Id))
            ->getJson('/api/v1/network/ipam/assignments');

        $response->assertStatus(200);
        $assignments = $response->json('data') ?? [];

        foreach ($assignments as $assignment) {
            $this->assertEquals($this->tenant2Id, (int) $assignment['tenant_id'], 'Reseller should not see tenant 3 IP assignments');
            $this->assertNotEquals($assignment3->id, $assignment['id']);
        }
    }

    /**
     * P0-3-5: Reseller cannot release another tenant's IP assignments.
     */
    public function test_reseller_cannot_release_other_tenant_ip_assignment(): void
    {
        $assignment3 = IpAssignmentHistory::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant3Id,
            'subscriber_id' => $this->generateSubscriberId(),
            'framed_ip' => '10.10.10.51',
            'assigned_at' => now(),
        ]);

        // Reseller (tenant 2) tries to release tenant 3's assignment
        $response = $this->withHeaders($this->apiAuthHeaders(RbacService::ROLE_RESELLER_AGENT, $this->tenant2Id))
            ->postJson("/api/v1/network/ipam/release?ip={$assignment3->framed_ip}");

        $this->assertContains(
            $response->status(),
            [403, 404],
            "Expected 403/404 for releasing another tenant's IP, got {$response->status()}: ".json_encode($response->json())
        );
    }

    /**
     * P0-3-6: Billing clerk has no IPAM access whatsoever.
     */
    public function test_billing_clerk_no_ipam_access(): void
    {
        $response = $this->withHeaders($this->apiAuthHeaders(RbacService::ROLE_BILLING_CLERK, 1))
            ->getJson('/api/v1/network/ipam/pools');

        $this->assertContains(
            $response->status(),
            [403, 404],
            "Expected 403/404 for billing clerk IPAM access, got {$response->status()}: ".json_encode($response->json())
        );
    }

    /**
     * P0-3-7: Direct Eloquent query strictly respects TenantScope on IP pools.
     */
    public function test_eloquent_ip_pool_tenant_scope_no_leak(): void
    {
        IpPool::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant2Id,
            'pool_name' => 'scoped_t2_'.Str::random(5),
            'subnet_cidr' => '192.168.103.0/24',
        ]);
        IpPool::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant3Id,
            'pool_name' => 'scoped_t3_'.Str::random(5),
            'subnet_cidr' => '192.168.104.0/24',
        ]);

        $tenantContext = app(TenantContext::class);
        $tenantContext->setTenantId($this->tenant2Id);
        $tenantContext->setSuperAdmin(false);

        $pools = IpPool::all();
        $this->assertNotEmpty($pools);

        foreach ($pools as $pool) {
            $this->assertEquals($this->tenant2Id, (int) $pool->tenant_id, 'Tenant scope should filter IP pools to current tenant only');
        }
    }

    private function generateSubscriberId(): string
    {
        return (string) Str::uuid();
    }
}
