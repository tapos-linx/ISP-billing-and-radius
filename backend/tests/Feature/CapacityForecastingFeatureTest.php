<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Region;
use App\Models\Tenant;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

class CapacityForecastingFeatureTest extends TestCase
{
    use AuthenticatesApiUsers;
    use DatabaseTransactions;

    private int $regionId;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();

        Tenant::firstOrCreate(['id' => 1], ['name' => 'Tenant 1', 'slug' => 'tenant-1', 'type' => 'carrier', 'status' => 'active']);
        Tenant::firstOrCreate(['id' => 2], ['name' => 'Tenant 2', 'slug' => 'tenant-2', 'type' => 'reseller', 'status' => 'active']);

        $region = Region::firstOrCreate(
            ['code' => 'CAPTEST-DHK'],
            ['name' => 'Capacity Test Dhaka', 'timezone' => 'Asia/Dhaka', 'is_active' => true]
        );
        $this->regionId = (int) $region->id;
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    public function test_unauthenticated_user_cannot_access_capacity_forecast_endpoints(): void
    {
        $this->postJson('/api/v1/analytics/capacity/forecast', [])->assertStatus(401);
        $this->postJson('/api/v1/regions/forecasts', [])->assertStatus(401);
        $this->getJson('/api/v1/regions/forecasts')->assertStatus(401);
    }

    public function test_user_without_permission_cannot_access_capacity_forecasts(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_BILLING_AUDITOR, 1);

        $this->postJson('/api/v1/analytics/capacity/forecast', [
            'resource_type' => 'pon_port',
            'resource_id' => 'PON-1/1/1',
            'current_utilization_pct' => 50,
            'daily_growth_rate_pct' => 1,
        ], $headers)->assertStatus(403);

        $this->postJson('/api/v1/regions/forecasts', [
            'region_id' => $this->regionId,
            'resource_type' => 'olt_uplink',
            'resource_id' => 'OLT-1',
            'current_utilization_pct' => 50,
        ], $headers)->assertStatus(403);

        $this->getJson('/api/v1/regions/forecasts', $headers)->assertStatus(403);
    }

    public function test_analytics_capacity_forecast_happy_path(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_NOC_ENGINEER, 1);

        $response = $this->postJson('/api/v1/analytics/capacity/forecast', [
            'resource_type' => 'pon_port',
            'resource_id' => 'PON-1/1/1',
            'current_utilization_pct' => 80,
            'daily_growth_rate_pct' => 2,
        ], $headers);

        $response->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.tenant_id', 1)
            ->assertJsonPath('data.resource_type', 'pon_port')
            ->assertJsonPath('data.resource_id', 'PON-1/1/1')
            ->assertJsonPath('data.days_to_exhaustion', 10);
    }

    public function test_regional_forecast_happy_path_and_list(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_NOC_ENGINEER, 1);

        $create = $this->postJson('/api/v1/regions/forecasts', [
            'region_id' => $this->regionId,
            'resource_type' => 'olt_uplink',
            'resource_id' => 'OLT-DHK-01',
            'current_utilization_pct' => 70,
            'daily_growth_rate_pct' => 1.5,
        ], $headers);

        $create->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.region_id', $this->regionId)
            ->assertJsonPath('data.resource_type', 'olt_uplink')
            ->assertJsonPath('data.resource_id', 'OLT-DHK-01')
            ->assertJsonPath('data.days_to_exhaustion', 20);

        $forecastId = (string) $create->json('data.forecast_id');

        $this->getJson('/api/v1/regions/forecasts?region_id='.$this->regionId, $headers)
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.forecast_id', $forecastId)
            ->assertJsonPath('data.0.region_id', $this->regionId);
    }

    public function test_cross_tenant_isolation_on_regional_forecast_list(): void
    {
        $headersTenant1 = $this->apiAuthHeaders(RbacService::ROLE_NOC_ENGINEER, 1);
        $headersTenant2 = $this->apiAuthHeaders(RbacService::ROLE_NOC_ENGINEER, 2);

        $create = $this->postJson('/api/v1/regions/forecasts', [
            'region_id' => $this->regionId,
            'resource_type' => 'bandwidth',
            'resource_id' => 'BW-TENANT-1',
            'current_utilization_pct' => 60,
            'daily_growth_rate_pct' => 1,
        ], $headersTenant1);
        $create->assertStatus(201);

        // Tenant 2 sees none of tenant 1 forecasts
        $this->getJson('/api/v1/regions/forecasts', $headersTenant2)
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 0);

        // Tenant 2 cannot create a forecast stamped as tenant 1
        $this->postJson('/api/v1/regions/forecasts', [
            'tenant_id' => 1,
            'region_id' => $this->regionId,
            'resource_type' => 'bandwidth',
            'resource_id' => 'BW-CROSS-TENANT',
            'current_utilization_pct' => 60,
        ], $headersTenant2)->assertStatus(403);

        // Tenant 2 cannot create an analytics forecast stamped as tenant 1
        $this->postJson('/api/v1/analytics/capacity/forecast', [
            'tenant_id' => 1,
            'resource_type' => 'cgnat_pool',
            'resource_id' => 'CGNAT-CROSS',
            'current_utilization_pct' => 60,
            'daily_growth_rate_pct' => 1,
        ], $headersTenant2)->assertStatus(403);
    }

    public function test_capacity_forecast_validation_fails_with_422(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_NOC_ENGINEER, 1);

        // Analytics capacity forecast
        $this->postJson('/api/v1/analytics/capacity/forecast', [
            'resource_type' => 'not_a_valid_type',
            'resource_id' => '',
            'current_utilization_pct' => 150,
            'daily_growth_rate_pct' => -1,
        ], $headers)->assertStatus(422);

        $this->postJson('/api/v1/analytics/capacity/forecast', [], $headers)
            ->assertStatus(422);

        // Regional forecast
        $this->postJson('/api/v1/regions/forecasts', [
            'region_id' => $this->regionId,
            'resource_type' => 'olt_uplink',
            'resource_id' => 'OLT-1',
            'current_utilization_pct' => 101,
        ], $headers)->assertStatus(422);

        $this->postJson('/api/v1/regions/forecasts', [
            'region_id' => 99999999,
            'resource_type' => 'olt_uplink',
            'resource_id' => 'OLT-1',
            'current_utilization_pct' => 50,
        ], $headers)->assertStatus(422);

        $this->postJson('/api/v1/regions/forecasts', [], $headers)
            ->assertStatus(422);
    }
}
