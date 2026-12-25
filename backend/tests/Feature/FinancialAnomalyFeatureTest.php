<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BillingReconciliationGap;
use App\Models\FinancialAnomaly;
use App\Models\FinancialAnomalyRule;
use App\Models\RevenueLeakageTracker;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * P2-28: Financial Anomaly Detection feature coverage.
 */
class FinancialAnomalyFeatureTest extends TestCase
{
    use AuthenticatesApiUsers;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();

        $now = now();
        DB::table('tenants')->insertOrIgnore([
            ['id' => 1, 'name' => 'Tenant 1', 'slug' => 'tenant-1', 'type' => 'carrier', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'Tenant 2', 'slug' => 'tenant-2', 'type' => 'reseller', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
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
    private function rulePayload(): array
    {
        return [
            'name' => 'Duplicate invoice detection',
            'category' => 'billing',
            'description' => 'Flags duplicate invoices for a billing period',
            'threshold_value' => 1000.5,
            'threshold_operator' => '>',
            'lookback_days' => 14,
            'severity' => 'high',
            'is_active' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function anomalyPayload(): array
    {
        return [
            'entity_type' => 'invoice',
            'entity_id' => (string) Str::uuid(),
            'anomaly_type' => 'duplicate_invoice',
            'expected_value' => 1000,
            'actual_value' => 1500,
            'deviation_pct' => 50,
            'financial_impact_bdt' => 500.25,
            'severity' => 'high',
            'status' => 'open',
            'context' => ['period' => '2026-12'],
        ];
    }

    public function test_unauthenticated_user_cannot_access_financial_anomaly_endpoints(): void
    {
        $anomalyId = (string) Str::uuid();

        $this->postJson('/api/v1/financial-anomaly/rules', [])->assertStatus(401);
        $this->postJson('/api/v1/financial-anomaly/detect', [])->assertStatus(401);
        $this->postJson('/api/v1/financial-anomaly/anomalies', [])->assertStatus(401);
        $this->putJson('/api/v1/financial-anomaly/anomalies/'.$anomalyId.'/investigate', [])->assertStatus(401);
        $this->postJson('/api/v1/financial-anomaly/leakage', [])->assertStatus(401);
        $this->postJson('/api/v1/financial-anomaly/reconciliation-gaps', [])->assertStatus(401);
        $this->getJson('/api/v1/financial-anomaly/anomalies')->assertStatus(401);
    }

    public function test_role_without_reports_audit_permission_is_rejected(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_BILLING_CLERK, 1);
        $anomalyId = (string) Str::uuid();

        $this->postJson('/api/v1/financial-anomaly/rules', $this->rulePayload(), $headers)->assertStatus(403);
        $this->postJson('/api/v1/financial-anomaly/detect', [], $headers)->assertStatus(403);
        $this->postJson('/api/v1/financial-anomaly/anomalies', $this->anomalyPayload(), $headers)->assertStatus(403);
        $this->putJson('/api/v1/financial-anomaly/anomalies/'.$anomalyId.'/investigate', [
            'status' => 'resolved',
        ], $headers)->assertStatus(403);
        $this->postJson('/api/v1/financial-anomaly/leakage', [
            'leakage_category' => 'unbilled_usage',
            'description' => 'Unbilled usage',
            'estimated_monthly_loss_bdt' => 500,
        ], $headers)->assertStatus(403);
        $this->postJson('/api/v1/financial-anomaly/reconciliation-gaps', [
            'source_system' => 'billing',
            'target_system' => 'ledger',
            'reconciliation_type' => 'monthly',
            'source_total_bdt' => 1000,
            'target_total_bdt' => 900,
            'source_count' => 10,
            'target_count' => 9,
            'period_start' => now()->startOfMonth()->toDateTimeString(),
            'period_end' => now()->toDateTimeString(),
        ], $headers)->assertStatus(403);
        $this->getJson('/api/v1/financial-anomaly/anomalies', $headers)->assertStatus(403);
    }

    public function test_financial_anomaly_validation_fails_with_422_on_invalid_data(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);
        $anomalyId = (string) Str::uuid();

        // Rule: required fields and operator whitelist.
        $this->postJson('/api/v1/financial-anomaly/rules', [], $headers)->assertStatus(422);
        $this->postJson('/api/v1/financial-anomaly/rules', array_merge(
            $this->rulePayload(),
            ['threshold_operator' => '~=']
        ), $headers)->assertStatus(422);

        // Anomaly: required fields.
        $this->postJson('/api/v1/financial-anomaly/anomalies', [], $headers)->assertStatus(422);
        $this->postJson('/api/v1/financial-anomaly/anomalies', array_merge(
            $this->anomalyPayload(),
            ['deviation_pct' => 'not-a-number']
        ), $headers)->assertStatus(422);

        // Investigate: invalid status.
        $this->putJson('/api/v1/financial-anomaly/anomalies/'.$anomalyId.'/investigate', [
            'status' => 'not-a-status',
        ], $headers)->assertStatus(422);

        // Leakage: required fields.
        $this->postJson('/api/v1/financial-anomaly/leakage', [], $headers)->assertStatus(422);

        // Reconciliation gap: required fields and non-negative counts.
        $this->postJson('/api/v1/financial-anomaly/reconciliation-gaps', [], $headers)->assertStatus(422);
        $this->postJson('/api/v1/financial-anomaly/reconciliation-gaps', [
            'source_system' => 'billing',
            'target_system' => 'ledger',
            'reconciliation_type' => 'monthly',
            'source_total_bdt' => 1000,
            'target_total_bdt' => 900,
            'source_count' => -1,
            'target_count' => 9,
            'period_start' => now()->startOfMonth()->toDateTimeString(),
            'period_end' => now()->toDateTimeString(),
        ], $headers)->assertStatus(422);
    }

    public function test_financial_anomaly_full_lifecycle(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        // 1. Create rule (detection_config omitted -> defaults to empty array).
        $rule = $this->postJson('/api/v1/financial-anomaly/rules', $this->rulePayload(), $headers);
        $rule->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.name', 'Duplicate invoice detection')
            ->assertJsonPath('data.category', 'billing')
            ->assertJsonPath('data.threshold_value', fn ($val) => (float) $val === 1000.5)
            ->assertJsonPath('data.threshold_operator', '>')
            ->assertJsonPath('data.lookback_days', 14)
            ->assertJsonPath('data.severity', 'high')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('error', null);
        $ruleId = (string) $rule->json('data.rule_id');
        $this->assertNotSame('', $ruleId);

        // 2. Run detection (simulation).
        $this->postJson('/api/v1/financial-anomaly/detect', [], $headers)
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.tenant_id', 1)
            ->assertJsonPath('data.rules_evaluated', 1)
            ->assertJsonPath('data.detected_at', fn ($val) => is_string($val))
            ->assertJsonPath('data.anomaly_candidates.0.rule_id', $ruleId)
            ->assertJsonPath('data.anomaly_candidates.0.simulated', true)
            ->assertJsonPath('error', null);

        // 3. Record anomaly.
        $payload = array_merge($this->anomalyPayload(), ['rule_id' => $ruleId]);
        $anomaly = $this->postJson('/api/v1/financial-anomaly/anomalies', $payload, $headers);
        $anomaly->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.tenant_id', 1)
            ->assertJsonPath('data.entity_type', 'invoice')
            ->assertJsonPath('data.entity_id', $payload['entity_id'])
            ->assertJsonPath('data.anomaly_type', 'duplicate_invoice')
            ->assertJsonPath('data.deviation_pct', fn ($val) => (float) $val === 50.0)
            ->assertJsonPath('data.financial_impact_bdt', fn ($val) => (float) $val === 500.25)
            ->assertJsonPath('data.severity', 'high')
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.detected_at', fn ($val) => is_string($val))
            ->assertJsonPath('error', null);
        $anomalyId = (string) $anomaly->json('data.anomaly_id');

        // 4. List open anomalies.
        $listed = $this->getJson('/api/v1/financial-anomaly/anomalies', $headers)->assertStatus(200)->json('data');
        $this->assertIsArray($listed);
        $anomalyIds = array_map(static fn ($row) => is_array($row) ? ($row['anomaly_id'] ?? null) : null, $listed);
        $this->assertContains($anomalyId, $anomalyIds);

        // 5. Investigate/resolve anomaly.
        $this->putJson('/api/v1/financial-anomaly/anomalies/'.$anomalyId.'/investigate', [
            'status' => 'resolved',
            'resolution' => 'confirmed_duplicate',
            'investigator_notes' => 'Duplicate invoice confirmed',
        ], $headers)
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.anomaly_id', $anomalyId)
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.resolution', 'confirmed_duplicate')
            ->assertJsonPath('data.resolved_at', fn ($val) => is_string($val))
            ->assertJsonPath('error', null);

        // Resolved anomaly no longer appears in open list.
        $afterResolve = $this->getJson('/api/v1/financial-anomaly/anomalies', $headers)->assertStatus(200)->json('data');
        $this->assertIsArray($afterResolve);
        $afterIds = array_map(static fn ($row) => is_array($row) ? ($row['anomaly_id'] ?? null) : null, $afterResolve);
        $this->assertNotContains($anomalyId, $afterIds);

        // 6. Track revenue leakage.
        $this->postJson('/api/v1/financial-anomaly/leakage', [
            'leakage_category' => 'unbilled_usage',
            'description' => 'Usage not billed after plan change',
            'estimated_monthly_loss_bdt' => 12500.5,
            'confirmed_loss_bdt' => 3000,
            'status' => 'investigating',
        ], $headers)
            ->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.tenant_id', 1)
            ->assertJsonPath('data.leakage_category', 'unbilled_usage')
            ->assertJsonPath('data.estimated_monthly_loss_bdt', fn ($val) => (float) $val === 12500.5)
            ->assertJsonPath('data.status', 'investigating')
            ->assertJsonPath('data.detected_at', fn ($val) => is_string($val))
            ->assertJsonPath('error', null);

        // 7. Record reconciliation gap.
        $this->postJson('/api/v1/financial-anomaly/reconciliation-gaps', [
            'source_system' => 'billing',
            'target_system' => 'general_ledger',
            'reconciliation_type' => 'monthly_revenue',
            'source_total_bdt' => 100000,
            'target_total_bdt' => 90000,
            'source_count' => 100,
            'target_count' => 90,
            'period_start' => now()->startOfMonth()->toDateTimeString(),
            'period_end' => now()->toDateTimeString(),
        ], $headers)
            ->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.source_system', 'billing')
            ->assertJsonPath('data.target_system', 'general_ledger')
            ->assertJsonPath('data.variance_bdt', fn ($val) => (float) $val === 10000.0)
            ->assertJsonPath('data.variance_pct', fn ($val) => (float) $val === 10.0)
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.detected_at', fn ($val) => is_string($val))
            ->assertJsonPath('error', null);

        PostgresTenantGuc::set(1);
        $storedRule = FinancialAnomalyRule::withoutGlobalScopes()->where('rule_id', $ruleId)->first();
        $this->assertNotNull($storedRule);
        $this->assertIsArray($storedRule->detection_config);

        $storedAnomaly = FinancialAnomaly::withoutGlobalScopes()->where('anomaly_id', $anomalyId)->first();
        $this->assertNotNull($storedAnomaly);
        $this->assertSame('resolved', $storedAnomaly->status);
        $this->assertNotNull($storedAnomaly->resolved_at);

        $this->assertSame(1, RevenueLeakageTracker::withoutGlobalScopes()->where('tenant_id', 1)->count());
        $this->assertSame(1, BillingReconciliationGap::withoutGlobalScopes()->where('tenant_id', 1)->count());
    }

    public function test_tenant_2_cannot_list_or_investigate_tenant_1_anomalies(): void
    {
        $headersTenant1 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);
        $headersTenant2 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 2);

        $rule = $this->postJson('/api/v1/financial-anomaly/rules', $this->rulePayload(), $headersTenant1);
        $rule->assertStatus(201);
        $ruleId = (string) $rule->json('data.rule_id');

        $anomaly = $this->postJson('/api/v1/financial-anomaly/anomalies', array_merge(
            $this->anomalyPayload(),
            ['rule_id' => $ruleId]
        ), $headersTenant1);
        $anomaly->assertStatus(201);
        $anomalyId = (string) $anomaly->json('data.anomaly_id');

        // Tenant 2 cannot list Tenant 1's open anomaly.
        $listed = $this->getJson('/api/v1/financial-anomaly/anomalies', $headersTenant2)->assertStatus(200)->json('data');
        $this->assertIsArray($listed);
        $listedIds = array_map(static fn ($row) => is_array($row) ? ($row['anomaly_id'] ?? null) : null, $listed);
        $this->assertNotContains($anomalyId, $listedIds);

        // Tenant 2 cannot investigate Tenant 1's anomaly.
        $this->putJson('/api/v1/financial-anomaly/anomalies/'.$anomalyId.'/investigate', [
            'status' => 'false_positive',
            'resolution' => 'cross_tenant_attempt',
        ], $headersTenant2)->assertStatus(404);

        // Tenant 1 anomaly remains open and untouched.
        PostgresTenantGuc::set(1);
        $stored = FinancialAnomaly::withoutGlobalScopes()->where('anomaly_id', $anomalyId)->first();
        $this->assertNotNull($stored);
        $this->assertSame(1, $stored->tenant_id);
        $this->assertSame('open', $stored->status);
        $this->assertNull($stored->resolution);
        $this->assertNull($stored->resolved_at);

        // Tenant 2 cannot reference Tenant 1's rule in its own anomaly.
        $this->postJson('/api/v1/financial-anomaly/anomalies', array_merge(
            $this->anomalyPayload(),
            ['rule_id' => $ruleId]
        ), $headersTenant2)->assertStatus(404);

        // Tenant 2 detect run only evaluates Tenant 2 rules.
        $this->postJson('/api/v1/financial-anomaly/detect', [], $headersTenant2)
            ->assertStatus(200)
            ->assertJsonPath('data.tenant_id', 2)
            ->assertJsonPath('data.rules_evaluated', 0)
            ->assertJsonPath('data.anomaly_candidates', []);

        // Tenant 1 still lists its own open anomaly.
        $listedT1 = $this->getJson('/api/v1/financial-anomaly/anomalies', $headersTenant1)->assertStatus(200)->json('data');
        $this->assertIsArray($listedT1);
        $listedT1Ids = array_map(static fn ($row) => is_array($row) ? ($row['anomaly_id'] ?? null) : null, $listedT1);
        $this->assertContains($anomalyId, $listedT1Ids);

        PostgresTenantGuc::set(1);
        $this->assertSame(1, FinancialAnomaly::withoutGlobalScopes()
            ->where('tenant_id', 1)
            ->where('anomaly_id', $anomalyId)
            ->count());
    }

    public function test_tenant_2_cannot_forge_tenant_id_when_recording_anomaly(): void
    {
        $headersTenant2 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 2);

        $this->postJson('/api/v1/financial-anomaly/anomalies', array_merge(
            $this->anomalyPayload(),
            ['tenant_id' => 1]
        ), $headersTenant2)->assertStatus(403);

        $this->assertSame(0, FinancialAnomaly::withoutGlobalScopes()
            ->where('tenant_id', 1)
            ->where('anomaly_type', 'duplicate_invoice')
            ->count());
    }
}
