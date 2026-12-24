<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SaasInvoice;
use App\Models\SaasSubscription;
use App\Models\SaasUsageRecord;
use App\Models\Subscriber;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * P2-26: SaaS Subscription Management feature coverage.
 */
class SaasSubscriptionFeatureTest extends TestCase
{
    use AuthenticatesApiUsers;
    use DatabaseTransactions;

    private string $subscriber1;

    private string $subscriber2;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();

        $now = now();
        DB::table('tenants')->insertOrIgnore([
            ['id' => 1, 'name' => 'Tenant 1', 'slug' => 'tenant-1', 'type' => 'carrier', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'Tenant 2', 'slug' => 'tenant-2', 'type' => 'reseller', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
        ]);
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SELECT setval(pg_get_serial_sequence('tenants', 'id'), COALESCE((SELECT MAX(id) FROM tenants), 1))");
        }

        $this->subscriber1 = (string) Str::uuid();
        $this->subscriber2 = (string) Str::uuid();

        Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $this->subscriber1,
            'tenant_id' => 1,
            'username' => 'saas-t1-'.Str::lower(Str::random(6)),
            'status' => 'active',
        ]);

        Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $this->subscriber2,
            'tenant_id' => 2,
            'username' => 'saas-t2-'.Str::lower(Str::random(6)),
            'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function planPayload(): array
    {
        return [
            'name' => 'Fiber 100 Mbps',
            'slug' => 'fiber-100-'.Str::lower(Str::random(8)),
            'description' => '100 Mbps symmetric residential plan',
            'monthly_price_bdt' => 1500.5,
            'annual_price_bdt' => 15000,
            'features' => ['static_ip', 'ipv6'],
            'limits' => ['subscribers' => 100],
            'billing_cycle' => 'monthly',
            'is_active' => true,
            'is_public' => true,
            'sort_order' => 5,
        ];
    }

    /**
     * Create a plan and a subscription for the given tenant through the API.
     *
     * @param  array<string, string>  $headers
     * @return array{plan_id: string, subscription_id: string}
     */
    private function createPlanAndSubscription(array $headers, string $subscriberId): array
    {
        $plan = $this->postJson('/api/v1/saas/plans', $this->planPayload(), $headers);
        $plan->assertStatus(201);
        $planId = (string) $plan->json('data.plan_id');

        $subscription = $this->postJson('/api/v1/saas/subscriptions', [
            'plan_id' => $planId,
            'subscriber_id' => $subscriberId,
        ], $headers);
        $subscription->assertStatus(201);

        return [
            'plan_id' => $planId,
            'subscription_id' => (string) $subscription->json('data.subscription_id'),
        ];
    }

    public function test_unauthenticated_user_cannot_access_saas_endpoints(): void
    {
        $subscriptionId = (string) Str::uuid();

        $this->postJson('/api/v1/saas/plans', [])->assertStatus(401);
        $this->getJson('/api/v1/saas/plans')->assertStatus(401);
        $this->postJson('/api/v1/saas/subscriptions', [])->assertStatus(401);
        $this->postJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/usage', [])->assertStatus(401);
        $this->postJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/invoice', [])->assertStatus(401);
        $this->postJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/cancel', [])->assertStatus(401);
        $this->getJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/usage-report?period=2026-12')->assertStatus(401);
    }

    public function test_role_without_subscriber_write_permissions_is_rejected(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_BILLING_AUDITOR, 1);
        $subscriptionId = (string) Str::uuid();

        $this->postJson('/api/v1/saas/plans', $this->planPayload(), $headers)->assertStatus(403);
        $this->postJson('/api/v1/saas/subscriptions', [
            'plan_id' => (string) Str::uuid(),
            'subscriber_id' => $this->subscriber1,
        ], $headers)->assertStatus(403);
        $this->postJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/usage', [
            'metric_name' => 'sms_sent',
            'quantity' => 1,
        ], $headers)->assertStatus(403);
        $this->postJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/invoice', [], $headers)->assertStatus(403);
        $this->postJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/cancel', [
            'cancel_reason' => 'Not allowed',
        ], $headers)->assertStatus(403);
    }

    public function test_role_without_subscriber_view_permission_is_rejected(): void
    {
        $headers = $this->apiAuthHeaders('Guest', 1);
        $subscriptionId = (string) Str::uuid();

        $this->getJson('/api/v1/saas/plans', $headers)->assertStatus(403);
        $this->getJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/usage-report?period=2026-12', $headers)
            ->assertStatus(403);
    }

    public function test_saas_validation_fails_with_422_on_invalid_data(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);
        $subscriptionId = (string) Str::uuid();

        // Plan: missing required fields.
        $this->postJson('/api/v1/saas/plans', [], $headers)->assertStatus(422);
        $this->postJson('/api/v1/saas/plans', array_merge(
            $this->planPayload(),
            ['monthly_price_bdt' => 'not-a-number']
        ), $headers)->assertStatus(422);

        // Subscription: missing required fields.
        $this->postJson('/api/v1/saas/subscriptions', [], $headers)->assertStatus(422);
        $this->postJson('/api/v1/saas/subscriptions', [
            'plan_id' => (string) Str::uuid(),
            'subscriber_id' => str_repeat('a', 65),
        ], $headers)->assertStatus(422);

        // Usage: missing metric / negative payload types.
        $this->postJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/usage', [], $headers)->assertStatus(422);
        $this->postJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/usage', [
            'metric_name' => str_repeat('m', 65),
            'quantity' => 5,
        ], $headers)->assertStatus(422);

        // Cancel: reason required.
        $this->postJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/cancel', [], $headers)->assertStatus(422);

        // Usage report: period required.
        $this->getJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/usage-report', $headers)->assertStatus(422);
    }

    public function test_saas_subscription_full_lifecycle(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        // 1. Create plan
        $plan = $this->postJson('/api/v1/saas/plans', $this->planPayload(), $headers);
        $plan->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.plan_id', fn ($val) => is_string($val) && $val !== '')
            ->assertJsonPath('data.name', 'Fiber 100 Mbps')
            ->assertJsonPath('data.monthly_price_bdt', fn ($val) => (float) $val === 1500.5)
            ->assertJsonPath('data.annual_price_bdt', fn ($val) => (float) $val === 15000.0)
            ->assertJsonPath('data.billing_cycle', 'monthly')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.is_public', true)
            ->assertJsonPath('data.created_at', fn ($val) => is_string($val))
            ->assertJsonPath('error', null);
        $planId = (string) $plan->json('data.plan_id');
        $slug = (string) $plan->json('data.slug');

        // 2. List plans
        $plans = $this->getJson('/api/v1/saas/plans', $headers)->assertStatus(200)->json('data');
        $this->assertIsArray($plans);
        $matches = array_values(array_filter(
            $plans,
            fn ($row) => is_array($row) && ($row['plan_id'] ?? null) === $planId
        ));
        $this->assertCount(1, $matches);
        $this->assertSame($slug, $matches[0]['slug']);

        // 3. Subscribe
        $subscription = $this->postJson('/api/v1/saas/subscriptions', [
            'plan_id' => $planId,
            'subscriber_id' => $this->subscriber1,
            'metadata' => ['source' => 'api-test'],
        ], $headers);
        $subscription->assertStatus(201)
            ->assertJsonPath('data.tenant_id', 1)
            ->assertJsonPath('data.plan_id', $planId)
            ->assertJsonPath('data.subscriber_id', $this->subscriber1)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.current_price_bdt', fn ($val) => (float) $val === 1500.5)
            ->assertJsonPath('data.current_period_start', fn ($val) => is_string($val))
            ->assertJsonPath('data.current_period_end', fn ($val) => is_string($val));
        $subscriptionId = (string) $subscription->json('data.subscription_id');

        // 4. Record usage
        $this->postJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/usage', [
            'metric_name' => 'sms_sent',
            'quantity' => 25,
            'unit' => 'count',
        ], $headers)
            ->assertStatus(201)
            ->assertJsonPath('data.subscription_id', $subscriptionId)
            ->assertJsonPath('data.metric_name', 'sms_sent')
            ->assertJsonPath('data.quantity', fn ($val) => (float) $val === 25.0)
            ->assertJsonPath('data.unit', 'count')
            ->assertJsonPath('data.recorded_at', fn ($val) => is_string($val));

        // 5. Generate invoice
        $this->postJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/invoice', [], $headers)
            ->assertStatus(201)
            ->assertJsonPath('data.subscription_id', $subscriptionId)
            ->assertJsonPath('data.total_bdt', fn ($val) => (float) $val === 1500.5)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.due_at', fn ($val) => is_string($val))
            ->assertJsonPath('data.simulated', false);

        // 6. Usage report
        $this->getJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/usage-report?period=2026-12', $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.subscription_id', $subscriptionId)
            ->assertJsonPath('data.plan_id', $planId)
            ->assertJsonPath('data.period', '2026-12')
            ->assertJsonPath('data.simulated', true)
            ->assertJsonPath('data.records_count', 1)
            ->assertJsonPath('data.records.0.metric_name', 'sms_sent')
            ->assertJsonPath('data.records.0.quantity', fn ($val) => (float) $val === 25.0);

        // 7. Cancel
        $this->postJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/cancel', [
            'cancel_reason' => 'Customer relocated',
        ], $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.subscription_id', $subscriptionId)
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancel_reason', 'Customer relocated')
            ->assertJsonPath('data.cancelled_at', fn ($val) => is_string($val));

        $stored = SaasSubscription::withoutGlobalScopes()->where('subscription_id', $subscriptionId)->first();
        $this->assertNotNull($stored);
        $this->assertSame('cancelled', $stored->status);
    }

    public function test_tenant_2_cannot_mutate_or_read_tenant_1_subscription(): void
    {
        $headersTenant1 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);
        $headersTenant2 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 2);

        ['subscription_id' => $subscriptionId] = $this->createPlanAndSubscription($headersTenant1, $this->subscriber1);

        $this->postJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/usage', [
            'metric_name' => 'sms_sent',
            'quantity' => 10,
        ], $headersTenant1)->assertStatus(201);

        // Tenant 2: all cross-tenant operations are rejected.
        $this->postJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/usage', [
            'metric_name' => 'sms_sent',
            'quantity' => 999,
        ], $headersTenant2)->assertStatus(404);

        $this->postJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/invoice', [], $headersTenant2)
            ->assertStatus(404);

        $this->postJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/cancel', [
            'cancel_reason' => 'Cross-tenant cancel attempt',
        ], $headersTenant2)->assertStatus(404);

        $this->getJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/usage-report?period=2026-12', $headersTenant2)
            ->assertStatus(404);

        // Tenant 1 state is untouched.
        $stored = SaasSubscription::withoutGlobalScopes()->where('subscription_id', $subscriptionId)->first();
        $this->assertNotNull($stored);
        $this->assertSame('active', $stored->status);
        $this->assertNull($stored->cancelled_at);
        $this->assertNull($stored->cancel_reason);

        $this->assertSame(1, SaasUsageRecord::withoutGlobalScopes()
            ->where('tenant_id', 1)
            ->where('subscription_id', $subscriptionId)
            ->count());

        $this->assertSame(0, SaasInvoice::withoutGlobalScopes()
            ->where('subscription_id', $subscriptionId)
            ->count());

        // Tenant 1 still reads its own usage report.
        $this->getJson('/api/v1/saas/subscriptions/'.$subscriptionId.'/usage-report?period=2026-12', $headersTenant1)
            ->assertStatus(200)
            ->assertJsonPath('data.records_count', 1)
            ->assertJsonPath('data.records.0.quantity', fn ($val) => (float) $val === 10.0);
    }

    public function test_tenant_2_cannot_forge_tenant_id_when_subscribing(): void
    {
        $headersTenant1 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);
        $headersTenant2 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 2);

        $plan = $this->postJson('/api/v1/saas/plans', $this->planPayload(), $headersTenant1);
        $plan->assertStatus(201);
        $planId = (string) $plan->json('data.plan_id');

        $this->postJson('/api/v1/saas/subscriptions', [
            'tenant_id' => 1,
            'plan_id' => $planId,
            'subscriber_id' => $this->subscriber1,
        ], $headersTenant2)->assertStatus(403);

        $this->assertSame(0, SaasSubscription::withoutGlobalScopes()
            ->where('tenant_id', 1)
            ->where('subscriber_id', $this->subscriber1)
            ->count());
    }

    public function test_subscribe_requires_subscriber_in_acting_tenant(): void
    {
        $headersTenant2 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 2);

        $plan = $this->postJson('/api/v1/saas/plans', $this->planPayload(), $headersTenant2);
        $plan->assertStatus(201);
        $planId = (string) $plan->json('data.plan_id');

        // Tenant 1's subscriber id must not be usable by Tenant 2.
        $this->postJson('/api/v1/saas/subscriptions', [
            'plan_id' => $planId,
            'subscriber_id' => $this->subscriber1,
        ], $headersTenant2)->assertStatus(404);

        $this->assertSame(0, SaasSubscription::withoutGlobalScopes()
            ->where('subscriber_id', $this->subscriber1)
            ->where('tenant_id', 2)
            ->count());
    }
}
