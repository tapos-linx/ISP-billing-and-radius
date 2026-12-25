<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\FraudCase;
use App\Models\FraudRiskScore;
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
 * P2-28: Fraud Detection feature coverage.
 */
class FraudDetectionFeatureTest extends TestCase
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
            'username' => 'fraud-t1-'.Str::lower(Str::random(6)),
            'status' => 'active',
        ]);

        Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $this->subscriber2,
            'tenant_id' => 2,
            'username' => 'fraud-t2-'.Str::lower(Str::random(6)),
            'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    private function seedRule(int $tenantId, string $name, float $weight): string
    {
        $ruleId = (string) Str::uuid();
        $now = now();

        PostgresTenantGuc::set($tenantId);
        DB::table('fraud_rules')->insert([
            'rule_id' => $ruleId,
            'tenant_id' => $tenantId,
            'name' => $name,
            'category' => 'velocity',
            'description' => 'Test fraud rule',
            'conditions' => json_encode(['window_minutes' => 10]),
            'severity' => 2,
            'risk_score_weight' => $weight,
            'is_active' => true,
            'auto_block' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $ruleId;
    }

    /**
     * @return array<string, mixed>
     */
    private function casePayload(): array
    {
        return [
            'subscriber_id' => $this->subscriber1,
            'case_type' => 'payment_fraud',
            'risk_score' => 6.5,
            'evidence' => ['source' => 'api-test'],
            'triggered_rules' => ['rapid_reauth'],
            'financial_impact_bdt' => 1250.5,
        ];
    }

    public function test_unauthenticated_user_cannot_access_fraud_endpoints(): void
    {
        $caseId = (string) Str::uuid();

        $this->postJson('/api/v1/fraud/evaluate-risk', [])->assertStatus(401);
        $this->postJson('/api/v1/fraud/cases', [])->assertStatus(401);
        $this->getJson('/api/v1/fraud/cases')->assertStatus(401);
        $this->putJson('/api/v1/fraud/cases/'.$caseId.'/resolve', [])->assertStatus(401);
        $this->postJson('/api/v1/fraud/velocity-checks', [])->assertStatus(401);
    }

    public function test_role_without_fraud_permissions_is_rejected(): void
    {
        $headers = $this->apiAuthHeaders('Guest', 1);
        $caseId = (string) Str::uuid();

        $this->postJson('/api/v1/fraud/evaluate-risk', [
            'subscriber_id' => $this->subscriber1,
        ], $headers)->assertStatus(403);
        $this->postJson('/api/v1/fraud/cases', $this->casePayload(), $headers)->assertStatus(403);
        $this->getJson('/api/v1/fraud/cases', $headers)->assertStatus(403);
        $this->putJson('/api/v1/fraud/cases/'.$caseId.'/resolve', [
            'status' => 'resolved',
        ], $headers)->assertStatus(403);
        $this->postJson('/api/v1/fraud/velocity-checks', [
            'subscriber_id' => $this->subscriber1,
            'check_type' => 'login_attempts',
            'count' => 5,
            'time_window_minutes' => 10,
            'threshold' => 3,
            'window_start' => now()->subMinutes(10)->toDateTimeString(),
            'window_end' => now()->toDateTimeString(),
        ], $headers)->assertStatus(403);
    }

    public function test_fraud_validation_fails_with_422_on_invalid_data(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);
        $caseId = (string) Str::uuid();

        // Evaluate risk: subscriber required.
        $this->postJson('/api/v1/fraud/evaluate-risk', [], $headers)->assertStatus(422);

        // Create case: case_type required, risk_score must be 0..100.
        $this->postJson('/api/v1/fraud/cases', [], $headers)->assertStatus(422);
        $this->postJson('/api/v1/fraud/cases', [
            'case_type' => 'payment_fraud',
            'risk_score' => 150,
        ], $headers)->assertStatus(422);

        // Resolve: invalid status value.
        $this->putJson('/api/v1/fraud/cases/'.$caseId.'/resolve', [
            'status' => 'not-a-status',
        ], $headers)->assertStatus(422);

        // Velocity check: missing and invalid fields.
        $this->postJson('/api/v1/fraud/velocity-checks', [], $headers)->assertStatus(422);
        $this->postJson('/api/v1/fraud/velocity-checks', [
            'subscriber_id' => $this->subscriber1,
            'check_type' => 'login_attempts',
            'count' => -1,
            'time_window_minutes' => 0,
            'threshold' => 3,
            'window_start' => now()->toDateTimeString(),
            'window_end' => now()->toDateTimeString(),
        ], $headers)->assertStatus(422);
    }

    public function test_fraud_detection_full_lifecycle(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        $ruleA = $this->seedRule(1, 'rapid_reauth', 3.5);
        $this->seedRule(1, 'impossible_travel', 2.0);
        // Tenant 2 rule must not affect Tenant 1's risk score.
        $this->seedRule(2, 'tenant_two_rule', 9.0);

        // 1. Evaluate risk.
        $this->postJson('/api/v1/fraud/evaluate-risk', [
            'subscriber_id' => $this->subscriber1,
        ], $headers)
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.tenant_id', 1)
            ->assertJsonPath('data.subscriber_id', $this->subscriber1)
            ->assertJsonPath('data.overall_score', fn ($val) => (float) $val === 5.5)
            ->assertJsonPath('data.risk_level', 'high')
            ->assertJsonPath('data.simulated', true)
            ->assertJsonPath('data.calculated_at', fn ($val) => is_string($val))
            ->assertJsonPath('data.component_scores.rapid_reauth.rule_id', $ruleA)
            ->assertJsonPath('data.component_scores', fn ($val) => is_array($val) && count($val) === 2)
            ->assertJsonPath('error', null);

        PostgresTenantGuc::set(1);
        $storedScore = FraudRiskScore::withoutGlobalScopes()
            ->where('tenant_id', 1)
            ->where('subscriber_id', $this->subscriber1)
            ->first();
        $this->assertNotNull($storedScore);
        $this->assertSame('high', $storedScore->risk_level);

        // 2. Create case.
        $case = $this->postJson('/api/v1/fraud/cases', $this->casePayload(), $headers);
        $case->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.tenant_id', 1)
            ->assertJsonPath('data.subscriber_id', $this->subscriber1)
            ->assertJsonPath('data.case_type', 'payment_fraud')
            ->assertJsonPath('data.risk_score', fn ($val) => (float) $val === 6.5)
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.created_at', fn ($val) => is_string($val))
            ->assertJsonPath('error', null);
        $caseId = (string) $case->json('data.case_id');
        $this->assertNotSame('', $caseId);

        // 3. List open cases.
        $listed = $this->getJson('/api/v1/fraud/cases', $headers)->assertStatus(200)->json('data');
        $this->assertIsArray($listed);
        $caseIds = array_map(static fn ($row) => is_array($row) ? ($row['case_id'] ?? null) : null, $listed);
        $this->assertContains($caseId, $caseIds);

        // 4. Resolve case.
        $this->putJson('/api/v1/fraud/cases/'.$caseId.'/resolve', [
            'status' => 'resolved',
            'resolution' => 'confirmed_fraud',
            'investigator_notes' => 'Confirmed by reviewer',
        ], $headers)
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.case_id', $caseId)
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.resolution', 'confirmed_fraud')
            ->assertJsonPath('data.resolved_at', fn ($val) => is_string($val))
            ->assertJsonPath('error', null);

        // Resolved case no longer appears in open list.
        $afterResolve = $this->getJson('/api/v1/fraud/cases', $headers)->assertStatus(200)->json('data');
        $this->assertIsArray($afterResolve);
        $afterIds = array_map(static fn ($row) => is_array($row) ? ($row['case_id'] ?? null) : null, $afterResolve);
        $this->assertNotContains($caseId, $afterIds);

        // 5. Record velocity check (above threshold).
        $this->postJson('/api/v1/fraud/velocity-checks', [
            'subscriber_id' => $this->subscriber1,
            'check_type' => 'login_attempts',
            'count' => 12,
            'time_window_minutes' => 10,
            'threshold' => 10,
            'window_start' => now()->subMinutes(10)->toDateTimeString(),
            'window_end' => now()->toDateTimeString(),
        ], $headers)
            ->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.subscriber_id', $this->subscriber1)
            ->assertJsonPath('data.check_type', 'login_attempts')
            ->assertJsonPath('data.count', 12)
            ->assertJsonPath('data.threshold', fn ($val) => (float) $val === 10.0)
            ->assertJsonPath('data.exceeded', true)
            ->assertJsonPath('data.window_start', fn ($val) => is_string($val))
            ->assertJsonPath('data.window_end', fn ($val) => is_string($val))
            ->assertJsonPath('error', null);

        PostgresTenantGuc::set(1);
        $stored = FraudCase::withoutGlobalScopes()->where('case_id', $caseId)->first();
        $this->assertNotNull($stored);
        $this->assertSame('resolved', $stored->status);
        $this->assertNotNull($stored->resolved_at);
    }

    public function test_tenant_2_cannot_list_or_resolve_tenant_1_fraud_case(): void
    {
        $headersTenant1 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);
        $headersTenant2 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 2);

        $case = $this->postJson('/api/v1/fraud/cases', $this->casePayload(), $headersTenant1);
        $case->assertStatus(201);
        $caseId = (string) $case->json('data.case_id');

        // Tenant 2 cannot list Tenant 1's open case.
        $listed = $this->getJson('/api/v1/fraud/cases', $headersTenant2)->assertStatus(200)->json('data');
        $this->assertIsArray($listed);
        $listedIds = array_map(static fn ($row) => is_array($row) ? ($row['case_id'] ?? null) : null, $listed);
        $this->assertNotContains($caseId, $listedIds);

        // Tenant 2 cannot resolve Tenant 1's case.
        $this->putJson('/api/v1/fraud/cases/'.$caseId.'/resolve', [
            'status' => 'rejected',
            'resolution' => 'cross_tenant_attempt',
        ], $headersTenant2)->assertStatus(404);

        // Tenant 1 case remains open and untouched.
        PostgresTenantGuc::set(1);
        $stored = FraudCase::withoutGlobalScopes()->where('case_id', $caseId)->first();
        $this->assertNotNull($stored);
        $this->assertSame(1, $stored->tenant_id);
        $this->assertSame('open', $stored->status);
        $this->assertNull($stored->resolution);
        $this->assertNull($stored->resolved_at);

        // Tenant 2 still cannot use Tenant 1's subscriber in a case or velocity check.
        $this->postJson('/api/v1/fraud/cases', [
            'subscriber_id' => $this->subscriber1,
            'case_type' => 'payment_fraud',
            'risk_score' => 4.0,
        ], $headersTenant2)->assertStatus(404);

        $this->postJson('/api/v1/fraud/velocity-checks', [
            'subscriber_id' => $this->subscriber1,
            'check_type' => 'login_attempts',
            'count' => 99,
            'time_window_minutes' => 10,
            'threshold' => 3,
            'window_start' => now()->subMinutes(10)->toDateTimeString(),
            'window_end' => now()->toDateTimeString(),
        ], $headersTenant2)->assertStatus(404);

        // Tenant 1 still sees its own open case.
        $listedT1 = $this->getJson('/api/v1/fraud/cases', $headersTenant1)->assertStatus(200)->json('data');
        $this->assertIsArray($listedT1);
        $listedT1Ids = array_map(static fn ($row) => is_array($row) ? ($row['case_id'] ?? null) : null, $listedT1);
        $this->assertContains($caseId, $listedT1Ids);
    }

    public function test_tenant_2_cannot_forge_tenant_id_when_creating_fraud_case(): void
    {
        $headersTenant2 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 2);

        $this->postJson('/api/v1/fraud/cases', [
            'tenant_id' => 1,
            'case_type' => 'payment_fraud',
            'risk_score' => 5.0,
        ], $headersTenant2)->assertStatus(403);

        $this->assertSame(0, FraudCase::withoutGlobalScopes()
            ->where('tenant_id', 1)
            ->where('case_type', 'payment_fraud')
            ->count());
    }
}
