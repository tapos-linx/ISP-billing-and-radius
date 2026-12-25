<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CreditProfile;
use App\Models\CreditRiskAlert;
use App\Models\Subscriber;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * P2-28: Credit-Risk Monitoring feature coverage.
 */
class CreditRiskFeatureTest extends TestCase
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

        $this->subscriber1 = (string) Str::uuid();
        $this->subscriber2 = (string) Str::uuid();

        Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $this->subscriber1,
            'tenant_id' => 1,
            'username' => 'credit-t1-'.Str::lower(Str::random(6)),
            'status' => 'active',
        ]);

        Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $this->subscriber2,
            'tenant_id' => 2,
            'username' => 'credit-t2-'.Str::lower(Str::random(6)),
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
    private function strategyPayload(): array
    {
        return [
            'name' => 'High risk dunning',
            'credit_tier' => 'poor',
            'days_overdue_min' => 1,
            'days_overdue_max' => 30,
            'actions' => ['sms_reminder', 'outbound_call'],
            'is_active' => true,
            'priority' => 10,
        ];
    }

    public function test_unauthenticated_user_cannot_access_credit_risk_endpoints(): void
    {
        $alertId = (string) Str::uuid();
        $subscriberId = (string) Str::uuid();

        $this->postJson('/api/v1/credit-risk/score', [])->assertStatus(401);
        $this->getJson('/api/v1/credit-risk/profile/'.$subscriberId)->assertStatus(401);
        $this->postJson('/api/v1/credit-risk/alerts', [])->assertStatus(401);
        $this->postJson('/api/v1/credit-risk/alerts/'.$alertId.'/acknowledge')->assertStatus(401);
        $this->postJson('/api/v1/credit-risk/payment-behavior', [])->assertStatus(401);
        $this->postJson('/api/v1/credit-risk/strategies', [])->assertStatus(401);
        $this->getJson('/api/v1/credit-risk/strategies')->assertStatus(401);
    }

    public function test_role_without_credit_risk_permissions_is_rejected(): void
    {
        $headers = $this->apiAuthHeaders('Guest', 1);
        $alertId = (string) Str::uuid();

        $this->postJson('/api/v1/credit-risk/score', [
            'subscriber_id' => $this->subscriber1,
        ], $headers)->assertStatus(403);
        $this->getJson('/api/v1/credit-risk/profile/'.$this->subscriber1, $headers)->assertStatus(403);
        $this->postJson('/api/v1/credit-risk/alerts', [
            'subscriber_id' => $this->subscriber1,
            'alert_type' => 'payment_overdue',
            'message' => 'Overdue payment',
        ], $headers)->assertStatus(403);
        $this->postJson('/api/v1/credit-risk/alerts/'.$alertId.'/acknowledge', [], $headers)->assertStatus(403);
        $this->postJson('/api/v1/credit-risk/payment-behavior', [
            'subscriber_id' => $this->subscriber1,
            'pattern_type' => 'avg_days_late',
            'value' => 5,
            'period_start' => now()->subMonth()->toDateTimeString(),
            'period_end' => now()->toDateTimeString(),
        ], $headers)->assertStatus(403);
        $this->postJson('/api/v1/credit-risk/strategies', $this->strategyPayload(), $headers)->assertStatus(403);
        $this->getJson('/api/v1/credit-risk/strategies', $headers)->assertStatus(403);
    }

    public function test_credit_risk_validation_fails_with_422_on_invalid_data(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        // Score: subscriber required.
        $this->postJson('/api/v1/credit-risk/score', [], $headers)->assertStatus(422);

        // Alerts: required fields.
        $this->postJson('/api/v1/credit-risk/alerts', [], $headers)->assertStatus(422);
        $this->postJson('/api/v1/credit-risk/alerts', [
            'subscriber_id' => $this->subscriber1,
            'alert_type' => 'payment_overdue',
        ], $headers)->assertStatus(422);

        // Payment behavior: required fields and numeric value.
        $this->postJson('/api/v1/credit-risk/payment-behavior', [], $headers)->assertStatus(422);
        $this->postJson('/api/v1/credit-risk/payment-behavior', [
            'subscriber_id' => $this->subscriber1,
            'pattern_type' => 'avg_days_late',
            'value' => 'not-a-number',
            'period_start' => now()->subMonth()->toDateTimeString(),
            'period_end' => now()->toDateTimeString(),
        ], $headers)->assertStatus(422);

        // Strategies: required fields and action items must be strings.
        // Requires subscribers.manage -> SuperAdmin.
        $superHeaders = $this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN, 1);
        $this->postJson('/api/v1/credit-risk/strategies', [], $superHeaders)->assertStatus(422);
        $this->postJson('/api/v1/credit-risk/strategies', array_merge(
            $this->strategyPayload(),
            ['actions' => [['nested' => 'not-a-string']]]
        ), $superHeaders)->assertStatus(422);
    }

    public function test_credit_risk_full_lifecycle(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);
        $superHeaders = $this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN, 1);

        // 1. Calculate score (baseline subscriber: no payment aggregates -> 500 / poor).
        $this->postJson('/api/v1/credit-risk/score', [
            'subscriber_id' => $this->subscriber1,
        ], $headers)
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.tenant_id', 1)
            ->assertJsonPath('data.subscriber_id', $this->subscriber1)
            ->assertJsonPath('data.credit_score', fn ($val) => (float) $val === 500.0)
            ->assertJsonPath('data.credit_tier', 'poor')
            ->assertJsonPath('data.credit_limit_bdt', fn ($val) => (float) $val === 5000.0)
            ->assertJsonPath('data.available_credit_bdt', fn ($val) => (float) $val === 5000.0)
            ->assertJsonPath('data.risk_factors', fn ($val) => is_array($val))
            ->assertJsonPath('data.last_calculated_at', fn ($val) => is_string($val))
            ->assertJsonPath('data.simulated', true)
            ->assertJsonPath('error', null);

        PostgresTenantGuc::set(1);
        $storedProfile = CreditProfile::withoutGlobalScopes()
            ->where('tenant_id', 1)
            ->where('subscriber_id', $this->subscriber1)
            ->first();
        $this->assertNotNull($storedProfile);
        $this->assertSame('poor', $storedProfile->credit_tier);

        // 2. Read profile.
        $this->getJson('/api/v1/credit-risk/profile/'.$this->subscriber1, $headers)
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.profile_id', $storedProfile->profile_id)
            ->assertJsonPath('data.subscriber_id', $this->subscriber1)
            ->assertJsonPath('data.credit_score', fn ($val) => (float) $val === 500.0)
            ->assertJsonPath('data.credit_tier', 'poor')
            ->assertJsonPath('data.credit_limit_bdt', fn ($val) => (float) $val === 5000.0)
            ->assertJsonPath('data.available_credit_bdt', fn ($val) => (float) $val === 5000.0)
            ->assertJsonPath('data.last_calculated_at', fn ($val) => is_string($val))
            ->assertJsonPath('error', null);

        // 3. Create alert.
        $alert = $this->postJson('/api/v1/credit-risk/alerts', [
            'subscriber_id' => $this->subscriber1,
            'alert_type' => 'payment_overdue',
            'severity' => 'high',
            'message' => 'Invoice overdue by 35 days',
            'context' => ['days_overdue' => 35],
        ], $headers);
        $alert->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.subscriber_id', $this->subscriber1)
            ->assertJsonPath('data.alert_type', 'payment_overdue')
            ->assertJsonPath('data.severity', 'high')
            ->assertJsonPath('data.message', 'Invoice overdue by 35 days')
            ->assertJsonPath('data.acknowledged', false)
            ->assertJsonPath('data.created_at', fn ($val) => is_string($val))
            ->assertJsonPath('error', null);
        $alertId = (string) $alert->json('data.alert_id');
        $this->assertNotSame('', $alertId);

        // 4. Acknowledge alert.
        $this->postJson('/api/v1/credit-risk/alerts/'.$alertId.'/acknowledge', [], $headers)
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.alert_id', $alertId)
            ->assertJsonPath('data.acknowledged', true)
            ->assertJsonPath('data.acknowledged_at', fn ($val) => is_string($val))
            ->assertJsonPath('error', null);

        PostgresTenantGuc::set(1);
        $storedAlert = CreditRiskAlert::withoutGlobalScopes()->where('alert_id', $alertId)->first();
        $this->assertNotNull($storedAlert);
        $this->assertTrue((bool) $storedAlert->acknowledged);

        // 5. Record payment behavior.
        $this->postJson('/api/v1/credit-risk/payment-behavior', [
            'subscriber_id' => $this->subscriber1,
            'pattern_type' => 'avg_days_late',
            'value' => 5.25,
            'period_start' => now()->subMonth()->toDateTimeString(),
            'period_end' => now()->toDateTimeString(),
            'details' => ['samples' => 3],
        ], $headers)
            ->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.subscriber_id', $this->subscriber1)
            ->assertJsonPath('data.pattern_type', 'avg_days_late')
            ->assertJsonPath('data.value', fn ($val) => (float) $val === 5.25)
            ->assertJsonPath('data.period_start', fn ($val) => is_string($val))
            ->assertJsonPath('data.period_end', fn ($val) => is_string($val))
            ->assertJsonPath('error', null);

        // 6. Create collection strategy (requires subscribers.manage -> SuperAdmin).
        $strategy = $this->postJson('/api/v1/credit-risk/strategies', $this->strategyPayload(), $superHeaders);
        $strategy->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.name', 'High risk dunning')
            ->assertJsonPath('data.credit_tier', 'poor')
            ->assertJsonPath('data.days_overdue_min', 1)
            ->assertJsonPath('data.days_overdue_max', 30)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.priority', 10)
            ->assertJsonPath('error', null);
        $strategyId = (string) $strategy->json('data.strategy_id');

        // 7. List strategies.
        $strategies = $this->getJson('/api/v1/credit-risk/strategies', $headers)->assertStatus(200)->json('data');
        $this->assertIsArray($strategies);
        $strategyIds = array_map(static fn ($row) => is_array($row) ? ($row['strategy_id'] ?? null) : null, $strategies);
        $this->assertContains($strategyId, $strategyIds);
    }

    public function test_tenant_2_cannot_read_or_mutate_tenant_1_credit_risk_resources(): void
    {
        $headersTenant1 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);
        $headersTenant2 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 2);
        $superTenant1 = $this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN, 1);
        $superTenant2 = $this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN, 2);

        // Tenant 1 creates profile and alert.
        $this->postJson('/api/v1/credit-risk/score', [
            'subscriber_id' => $this->subscriber1,
        ], $headersTenant1)->assertStatus(200);

        $alert = $this->postJson('/api/v1/credit-risk/alerts', [
            'subscriber_id' => $this->subscriber1,
            'alert_type' => 'payment_overdue',
            'message' => 'Tenant 1 alert',
        ], $headersTenant1);
        $alert->assertStatus(201);
        $alertId = (string) $alert->json('data.alert_id');

        $strategy = $this->postJson('/api/v1/credit-risk/strategies', $this->strategyPayload(), $superTenant1);
        $strategy->assertStatus(201);
        $strategyId = (string) $strategy->json('data.strategy_id');

        // Tenant 2 cannot read Tenant 1's profile.
        $this->getJson('/api/v1/credit-risk/profile/'.$this->subscriber1, $headersTenant2)
            ->assertStatus(404);

        // Tenant 2 cannot score Tenant 1's subscriber.
        $this->postJson('/api/v1/credit-risk/score', [
            'subscriber_id' => $this->subscriber1,
        ], $headersTenant2)->assertStatus(404);

        // Tenant 2 cannot create an alert or payment behavior for Tenant 1's subscriber.
        $this->postJson('/api/v1/credit-risk/alerts', [
            'subscriber_id' => $this->subscriber1,
            'alert_type' => 'payment_overdue',
            'message' => 'Cross-tenant alert',
        ], $headersTenant2)->assertStatus(404);

        $this->postJson('/api/v1/credit-risk/payment-behavior', [
            'subscriber_id' => $this->subscriber1,
            'pattern_type' => 'avg_days_late',
            'value' => 9,
            'period_start' => now()->subMonth()->toDateTimeString(),
            'period_end' => now()->toDateTimeString(),
        ], $headersTenant2)->assertStatus(404);

        // Tenant 2 cannot acknowledge Tenant 1's alert.
        $this->postJson('/api/v1/credit-risk/alerts/'.$alertId.'/acknowledge', [], $headersTenant2)
            ->assertStatus(404);

        PostgresTenantGuc::set(1);
        $storedAlert = CreditRiskAlert::withoutGlobalScopes()->where('alert_id', $alertId)->first();
        $this->assertNotNull($storedAlert);
        $this->assertSame(1, $storedAlert->tenant_id);
        $this->assertFalse((bool) $storedAlert->acknowledged);
        $this->assertNull($storedAlert->acknowledged_at);

        // Tenant 2 cannot see Tenant 1's strategies.
        $strategiesTenant2 = $this->getJson('/api/v1/credit-risk/strategies', $headersTenant2)
            ->assertStatus(200)
            ->json('data');
        $this->assertIsArray($strategiesTenant2);
        $idsTenant2 = array_map(static fn ($row) => is_array($row) ? ($row['strategy_id'] ?? null) : null, $strategiesTenant2);
        $this->assertNotContains($strategyId, $idsTenant2);

        // Tenant 2 SuperAdmin is still tenant-scoped to Tenant 2.
        $strategiesSuper2 = $this->getJson('/api/v1/credit-risk/strategies', $superTenant2)
            ->assertStatus(200)
            ->json('data');
        $this->assertIsArray($strategiesSuper2);
        $idsSuper2 = array_map(static fn ($row) => is_array($row) ? ($row['strategy_id'] ?? null) : null, $strategiesSuper2);
        $this->assertNotContains($strategyId, $idsSuper2);
    }

    public function test_tenant_2_cannot_forge_tenant_id_on_credit_risk_writes(): void
    {
        $headersTenant2 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 2);

        $this->postJson('/api/v1/credit-risk/alerts', [
            'tenant_id' => 1,
            'subscriber_id' => $this->subscriber2,
            'alert_type' => 'payment_overdue',
            'message' => 'Forged tenant attempt',
        ], $headersTenant2)->assertStatus(403);

        $this->postJson('/api/v1/credit-risk/score', [
            'tenant_id' => 1,
            'subscriber_id' => $this->subscriber2,
        ], $headersTenant2)->assertStatus(403);

        $this->assertSame(0, CreditRiskAlert::withoutGlobalScopes()
            ->where('tenant_id', 1)
            ->where('subscriber_id', $this->subscriber2)
            ->count());

        $this->assertSame(0, CreditProfile::withoutGlobalScopes()
            ->where('tenant_id', 1)
            ->where('subscriber_id', $this->subscriber2)
            ->count());
    }
}
