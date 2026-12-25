<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Http\Controllers\Api\V1\FieldAndCpeController;
use App\Http\Controllers\Api\V1\FinOpsAndBiController;
use App\Http\Controllers\Api\V1\NetworkAndFieldIntelligenceController;
use App\Models\InventoryWarehouse;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * Verifies authentication, RBAC role/permission gates, and fail-closed tenant
 * scoping on the 6 hardened Read/Ops routes and 12 previously auth-only routes.
 */
class ApiRouteAuthorizationHardeningTest extends TestCase
{
    use AuthenticatesApiUsers;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    private function nullTenantUser(string $role = RbacService::ROLE_TENANT_ADMIN): User
    {
        $user = new User;
        $user->forceFill([
            'id' => random_int(100000, 999999),
            'name' => 'Null Tenant Actor',
            'email' => 'null_'.Str::random(10).'@example.test',
            'role' => $role,
            'status' => 'active',
            'tenant_id' => null,
        ]);

        return $user;
    }

    public function test_six_previously_public_read_and_ops_routes_return_401_unauthenticated(): void
    {
        $warehouseId = (string) Str::uuid();

        $this->getJson('/api/v1/cpe/alarms/active')->assertStatus(401);
        $this->getJson('/api/v1/devices/poll')->assertStatus(401);
        $this->getJson("/api/v1/field-ops/inventory/warehouses/{$warehouseId}/stock")->assertStatus(401);
        $this->getJson('/api/v1/netflow/breakdown')->assertStatus(401);
        $this->postJson('/api/v1/webhooks/dispatch', [
            'event_type' => 'invoice.paid',
            'payload' => ['amount_bdt' => 100],
        ])->assertStatus(401);
        $this->postJson('/api/v1/field-mobile/sync-offline', [
            'technician_id' => (string) Str::uuid(),
            'device_uuid' => 'DEV-UNAUTH',
            'events' => [],
        ])->assertStatus(401);
    }

    public function test_admin_only_ops_routes_deny_unauthorized_and_null_tenant_roles(): void
    {
        Queue::fake();

        // Low-privilege roles denied on expire-overdue & webhooks/dispatch
        foreach ([RbacService::ROLE_RESELLER_AGENT, RbacService::ROLE_NOC_ENGINEER, RbacService::ROLE_BILLING_AUDITOR] as $role) {
            $headers = $this->apiAuthHeaders($role, 1);

            $this->postJson('/api/v1/jobs/expire-overdue', [], $headers)->assertStatus(403);
            $this->postJson('/api/v1/webhooks/dispatch', [
                'tenant_id' => 1,
                'event_type' => 'invoice.paid',
                'payload' => ['test' => true],
            ], $headers)->assertStatus(403);
        }

        // ResellerAgent denied on NOC-only endpoints
        $reseller = $this->apiAuthHeaders(RbacService::ROLE_RESELLER_AGENT, 1);
        $this->getJson('/api/v1/devices/poll', $reseller)->assertStatus(403);
        $this->getJson('/api/v1/cpe/alarms/active', $reseller)->assertStatus(403);

        // Null-tenant TenantAdmin fails closed (403) in controller guards
        // (users.tenant_id is also NOT NULL at the DB layer)
        Auth::setUser($this->nullTenantUser(RbacService::ROLE_TENANT_ADMIN));
        $nullCalls = [
            fn () => app(FieldAndCpeController::class)->getActiveAlarms(Request::create('/api/v1/cpe/alarms/active')),
            fn () => app(FinOpsAndBiController::class)->dispatchWebhookEvent(Request::create('/api/v1/webhooks/dispatch', 'POST', [
                'event_type' => 'invoice.paid',
                'payload' => ['test' => true],
            ])),
            fn () => app(NetworkAndFieldIntelligenceController::class)->syncOfflineEvents(Request::create('/api/v1/field-mobile/sync-offline', 'POST', [
                'technician_id' => (string) Str::uuid(),
                'device_uuid' => 'DEV-NULL',
                'events' => [['event_type' => 'ping']],
            ])),
        ];
        foreach ($nullCalls as $idx => $call) {
            try {
                $resp = $call();
                $this->assertSame(403, $resp->getStatusCode(), "Expected 403 for null-tenant call #{$idx}");
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode(), "Expected 403 HttpException for null-tenant call #{$idx}");
            }
        }
        Auth::forgetUser();

        // BillingAuditor lacks subscribers.view / invoices.view? Verify subscriber_update denied on sync-offline
        $auditor = $this->apiAuthHeaders(RbacService::ROLE_BILLING_AUDITOR, 1);
        $this->postJson('/api/v1/field-mobile/sync-offline', [
            'technician_id' => (string) Str::uuid(),
            'device_uuid' => 'DEV-AUD',
            'events' => [],
        ], $auditor)->assertStatus(403);
        $this->getJson('/api/v1/ip-pools', $auditor)->assertStatus(403);
        $aiResp = $this->postJson('/api/v1/ai/diagnose', ['subscriber_id' => 'sub-1'], $auditor);
        $this->assertNotSame(401, $aiResp->getStatusCode());
        $this->assertNotSame(403, $aiResp->getStatusCode());
    }

    public function test_authorized_roles_succeed_and_cross_tenant_idor_returns_403(): void
    {
        Queue::fake();

        $tenant1Admin = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        // expire-overdue allowed for TenantAdmin (queued)
        $this->postJson('/api/v1/jobs/expire-overdue', [], $tenant1Admin)
            ->assertStatus(200)
            ->assertJsonPath('status', 'queued');

        // Active alarms allowed for own tenant, denied for cross-tenant
        $this->getJson('/api/v1/cpe/alarms/active?tenant_id=1', $tenant1Admin)->assertStatus(200);
        $this->getJson('/api/v1/cpe/alarms/active?tenant_id=2', $tenant1Admin)->assertStatus(403);

        // Cross-tenant warehouse stock IDOR blocked (seed Tenant 2 fixture as SuperAdmin context)
        Auth::forgetUser();
        app(TenantContext::class)->setSuperAdmin(true);
        $warehouseT2 = InventoryWarehouse::withoutGlobalScopes()->create([
            'warehouse_id' => (string) Str::uuid(),
            'tenant_id' => 2,
            'name' => 'Tenant 2 Warehouse',
            'location' => 'Chittagong',
        ]);
        $subT2 = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 2,
            'username' => 'netflow_t2_'.Str::lower(Str::random(6)),
            'status' => 'active',
        ]);
        app(TenantContext::class)->reset();

        // Under fail-closed RLS, cross-tenant warehouse rows are invisible and return 404 (no existence oracle).
        $this->assertContains(
            $this->getJson("/api/v1/field-ops/inventory/warehouses/{$warehouseT2->warehouse_id}/stock", $tenant1Admin)->status(),
            [403, 404]
        );
        $this->assertContains(
            $this->getJson("/api/v1/inventory/warehouses/{$warehouseT2->warehouse_id}/stock", $tenant1Admin)->status(),
            [403, 404]
        );

        // Same-tenant warehouse stock succeeds
        $warehouseT1 = InventoryWarehouse::withoutGlobalScopes()->create([
            'warehouse_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'name' => 'Tenant 1 Warehouse',
            'location' => 'Dhaka',
        ]);
        $this->getJson("/api/v1/field-ops/inventory/warehouses/{$warehouseT1->warehouse_id}/stock", $tenant1Admin)
            ->assertStatus(200);

        // Cross-tenant NetFlow subscriber breakdown blocked
        $this->getJson("/api/v1/netflow/breakdown?subscriber_id={$subT2->subscriber_id}", $tenant1Admin)
            ->assertStatus(403);

        // Cross-tenant webhook dispatch blocked
        $this->postJson('/api/v1/webhooks/dispatch', [
            'tenant_id' => 2,
            'event_type' => 'invoice.paid',
            'payload' => ['amount_bdt' => 500],
        ], $tenant1Admin)->assertStatus(403);

        // Confirm zero hardcoded `?? 1` fallbacks remain in the 4 hardened methods
        $targets = [
            ['Http/Controllers/Api/V1/FieldAndCpeController.php', 'getActiveAlarms'],
            ['Http/Controllers/Api/V1/FieldAndCpeController.php', 'getWarehouseStock'],
            ['Http/Controllers/Api/V1/FinOpsAndBiController.php', 'dispatchWebhookEvent'],
            ['Http/Controllers/Api/V1/NetworkAndFieldIntelligenceController.php', 'syncOfflineEvents'],
        ];
        foreach ($targets as [$rel, $method]) {
            $src = (string) file_get_contents(app_path($rel));
            preg_match('/public function '.$method.'\([^)]*\)[^{]*\{(.*?)\n    \}/s', $src, $m);
            $body = $m[1] ?? '';
            $this->assertNotEmpty($body, "Method {$method} not found in {$rel}");
            $this->assertStringNotContainsString('?? 1', $body, "{$rel}::{$method} must not contain ?? 1 fallback");
        }
    }
}
