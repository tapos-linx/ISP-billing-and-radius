<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\FaultCorrelation;
use App\Models\FaultCorrelationRule;
use App\Models\Tenant;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

class FaultCorrelationFeatureTest extends TestCase
{
    use AuthenticatesApiUsers;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();

        Tenant::firstOrCreate(['id' => 1], ['name' => 'Tenant 1', 'slug' => 'tenant-1', 'type' => 'carrier', 'status' => 'active']);
        Tenant::firstOrCreate(['id' => 2], ['name' => 'Tenant 2', 'slug' => 'tenant-2', 'type' => 'reseller', 'status' => 'active']);
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    public function test_unauthenticated_user_cannot_access_fault_correlation_endpoints(): void
    {
        $this->getJson('/api/v1/fault-correlation')->assertStatus(401);
        $this->postJson('/api/v1/fault-correlation', [])->assertStatus(401);
        $this->postJson('/api/v1/fault-correlation/evaluate-rules', [])->assertStatus(401);
    }

    public function test_user_without_permission_cannot_create_fault_correlation(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_BILLING_AUDITOR, 1);

        $this->postJson('/api/v1/fault-correlation', [
            'correlation_type' => 'alarm_cluster',
            'source_alarm_ids' => [],
            'root_cause_alarm_id' => null,
            'confidence_score' => 0.75,
            'affected_resources' => [],
            'ai_analysis' => null,
        ], $headers)->assertStatus(403);
    }

    public function test_user_without_permission_cannot_list_fault_correlations(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_BILLING_AUDITOR, 1);

        $this->getJson('/api/v1/fault-correlation', $headers)->assertStatus(403);
        $this->postJson('/api/v1/fault-correlation/evaluate-rules', [], $headers)->assertStatus(403);
    }

    public function test_user_with_permission_can_create_fault_correlation(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        $response = $this->postJson('/api/v1/fault-correlation', [
            'correlation_type' => 'alarm_cluster',
            'source_alarm_ids' => ['ALM_001', 'ALM_002'],
            'root_cause_alarm_id' => '00000000-0000-0000-0000-000000000001',
            'confidence_score' => 0.85,
            'affected_resources' => ['router1', 'switch1'],
            'ai_analysis' => 'Correlation detected between network outages',
        ], $headers);

        $response->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.correlation_id', fn ($val) => is_string($val))
            ->assertJsonPath('data.tenant_id', 1)
            ->assertJsonPath('data.correlation_type', 'alarm_cluster')
            ->assertJsonPath('data.source_alarm_ids.0', 'ALM_001')
            ->assertJsonPath('data.root_cause_alarm_id', '00000000-0000-0000-0000-000000000001')
            ->assertJsonPath('data.confidence_score', 0.85)
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.affected_resources.0', 'router1')
            ->assertJsonPath('data.ai_analysis', 'Correlation detected between network outages');
    }

    public function test_fault_correlation_full_lifecycle(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        // Create
        $create = $this->postJson('/api/v1/fault-correlation', [
            'correlation_type' => 'pon_outage',
            'source_alarm_ids' => ['ALM_LIFECYCLE_1'],
            'confidence_score' => 0.9,
            'affected_resources' => ['olt-1'],
            'ai_analysis' => 'Lifecycle test',
        ], $headers);
        $create->assertStatus(201);
        $correlationId = (string) $create->json('data.correlation_id');

        // List
        $this->getJson('/api/v1/fault-correlation?per_page=10', $headers)
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.correlation_id', $correlationId)
            ->assertJsonPath('data.0.tenant_id', 1);

        // Show
        $this->getJson('/api/v1/fault-correlation/'.$correlationId, $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.correlation_id', $correlationId)
            ->assertJsonPath('data.tenant_id', 1)
            ->assertJsonPath('data.correlation_type', 'pon_outage');

        // Update status
        $this->putJson('/api/v1/fault-correlation/'.$correlationId.'/status', ['status' => 'investigating'], $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.correlation_id', $correlationId)
            ->assertJsonPath('data.status', 'investigating')
            ->assertJsonPath('data.updated_at', fn ($val) => is_string($val) || $val === null);

        // Evaluate rules
        $this->postJson('/api/v1/fault-correlation/evaluate-rules', [], $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.tenant_id', 1)
            ->assertJsonPath('data.evaluated_at', fn ($val) => is_string($val))
            ->assertJsonPath('data.rules_evaluated', fn ($val) => is_int($val))
            ->assertJsonPath('data.candidates', fn ($val) => is_array($val));
    }

    public function test_fault_correlation_index_returns_tenant_specific_data(): void
    {
        $correlation1 = FaultCorrelation::create([
            'correlation_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'correlation_type' => 'alarm_cluster',
            'source_alarm_ids' => ['ALM_001'],
            'confidence_score' => 0.75,
            'status' => 'open',
        ]);

        FaultCorrelation::create([
            'correlation_id' => (string) Str::uuid(),
            'tenant_id' => 2,
            'correlation_type' => 'alarm_cluster',
            'source_alarm_ids' => ['ALM_002'],
            'confidence_score' => 0.75,
            'status' => 'open',
        ]);

        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        $this->getJson('/api/v1/fault-correlation?per_page=10', $headers)
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.correlation_id', $correlation1->correlation_id)
            ->assertJsonPath('data.0.tenant_id', 1);
    }

    public function test_tenant_2_cannot_view_or_update_tenant_1_fault_correlation(): void
    {
        $correlation = FaultCorrelation::create([
            'correlation_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'correlation_type' => 'alarm_cluster',
            'source_alarm_ids' => ['ALM_001'],
            'confidence_score' => 0.75,
            'status' => 'open',
        ]);

        $headersTenant1 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);
        $headersTenant2 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 2);

        $this->getJson('/api/v1/fault-correlation/'.$correlation->correlation_id, $headersTenant2)
            ->assertStatus(404);

        $this->putJson('/api/v1/fault-correlation/'.$correlation->correlation_id.'/status', ['status' => 'resolved'], $headersTenant2)
            ->assertStatus(404);

        $this->getJson('/api/v1/fault-correlation', $headersTenant2)
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 0);

        $this->putJson('/api/v1/fault-correlation/'.$correlation->correlation_id.'/status', ['status' => 'resolved'], $headersTenant1)
            ->assertStatus(200);

        $this->getJson('/api/v1/fault-correlation/'.$correlation->correlation_id, $headersTenant1)
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'resolved');
    }

    public function test_tenant_2_cannot_override_tenant_1_tenant_id_on_create(): void
    {
        $headersTenant2 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 2);

        $this->postJson('/api/v1/fault-correlation', [
            'tenant_id' => 1,
            'correlation_type' => 'alarm_cluster',
            'source_alarm_ids' => ['ALM_CROSS'],
            'confidence_score' => 0.5,
        ], $headersTenant2)->assertStatus(403);
    }

    public function test_evaluate_rules_only_returns_active_rules_for_active_tenant(): void
    {
        FaultCorrelationRule::withoutGlobalScopes()->create([
            'rule_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'name' => 'Tenant 1 active rule',
            'alarm_type_pattern' => 'PON_DOWN',
            'time_window_minutes' => 15,
            'min_occurrences' => 3,
            'correlation_type' => 'pon_outage',
            'confidence_threshold' => 0.8,
            'is_active' => true,
            'action_template' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        FaultCorrelationRule::withoutGlobalScopes()->create([
            'rule_id' => (string) Str::uuid(),
            'tenant_id' => 2,
            'name' => 'Tenant 2 active rule',
            'alarm_type_pattern' => 'PON_DOWN',
            'time_window_minutes' => 15,
            'min_occurrences' => 3,
            'correlation_type' => 'pon_outage',
            'confidence_threshold' => 0.8,
            'is_active' => true,
            'action_template' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $headersTenant1 = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        $this->postJson('/api/v1/fault-correlation/evaluate-rules', [], $headersTenant1)
            ->assertStatus(200)
            ->assertJsonPath('data.tenant_id', 1)
            ->assertJsonPath('data.rules_evaluated', fn ($val) => is_int($val))
            ->assertJsonPath('data.candidates.0.rule_name', 'Tenant 1 active rule');
    }

    public function test_fault_correlation_validation_fails_with_422_on_invalid_data(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        $this->postJson('/api/v1/fault-correlation', [
            'correlation_type' => str_repeat('a', 65),
            'source_alarm_ids' => [str_repeat('b', 65)],
            'root_cause_alarm_id' => str_repeat('c', 65),
            'confidence_score' => 1.5,
            'affected_resources' => [str_repeat('d', 129)],
        ], $headers)->assertStatus(422);

        $this->putJson('/api/v1/fault-correlation/00000000-0000-0000-0000-000000000001/status', [
            'status' => 'not-a-status',
        ], $headers)->assertStatus(422);

        $this->putJson('/api/v1/fault-correlation/00000000-0000-0000-0000-000000000001/status', [], $headers)
            ->assertStatus(422);
    }
}
