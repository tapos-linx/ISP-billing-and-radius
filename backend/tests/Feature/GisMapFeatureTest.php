<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\NocCommandCenter;
use App\Models\User;
use App\Models\Zone;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

/**
 * P1-13: GPS/GIS network map (NocCommandCenter gis_map / getGisData).
 *
 * The GIS map is exposed through the NocCommandCenter Filament page (no public
 * HTTP route). This test verifies the fail-closed access gate, tenant-bound
 * access, and the GIS data payload structure returned by getGisData().
 */
class GisMapFeatureTest extends TestCase
{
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

    public function test_gis_map_denies_unauthenticated_access(): void
    {
        $this->assertFalse(NocCommandCenter::canAccess());
    }

    public function test_gis_map_denies_unauthorized_roles(): void
    {
        $user = $this->makeActor(RbacService::ROLE_BILLING_CLERK, 1);
        $this->actingAs($user);

        $this->assertFalse(NocCommandCenter::canAccess());
    }

    public function test_gis_map_requires_tenant_context_tenant_isolation(): void
    {
        $user = $this->makeActor(RbacService::ROLE_TENANT_ADMIN, null);
        $this->actingAs($user);

        $this->assertFalse(NocCommandCenter::canAccess());
    }

    public function test_gis_map_allows_tenant_admin_and_noc_engineer(): void
    {
        foreach ([RbacService::ROLE_TENANT_ADMIN, RbacService::ROLE_NOC_ENGINEER] as $role) {
            $user = $this->makeActor($role, 1);
            $this->actingAs($user);

            $this->assertTrue(
                NocCommandCenter::canAccess(),
                "{$role} must access the GIS map"
            );
        }
    }

    public function test_get_gis_data_returns_expected_map_layers(): void
    {
        Zone::withoutGlobalScopes()->create([
            'zone_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'code' => 'ZONE_DHAKA',
            'name' => 'Dhaka Zone',
            'status' => 'active',
            'latitude' => 23.8103,
            'longitude' => 90.4125,
        ]);

        app(TenantContext::class)->setTenantId(1);
        $method = new ReflectionMethod(NocCommandCenter::class, 'getGisData');
        $method->setAccessible(true);
        /** @var array<string, Collection> $data */
        $data = $method->invoke(new NocCommandCenter);

        // getGisData() returns Collections that are cast to arrays by Filament.
        // Collections will serialize to arrays in JSON response.
        $this->assertIsArray($data);
        $this->assertCount(6, $data);

        foreach (['zones', 'subzones', 'branches', 'distribution_boxes', 'olts', 'onus'] as $layer) {
            $this->assertArrayHasKey($layer, $data, "Missing GIS layer: {$layer}");
            // Each layer is an Eloquent Collection (iterable), not a plain array.
            $this->assertTrue(is_iterable($data[$layer]), "Layer {$layer} must be iterable");
        }

        $this->assertCount(1, $data['zones']);
        $this->assertSame('ZONE_DHAKA', $data['zones'][0]['code']);
    }

    public function test_get_gis_data_returns_empty_layers_without_geo_data(): void
    {
        app(TenantContext::class)->setSuperAdmin(false);
        app(TenantContext::class)->setTenantId(999999);
        // Pin the tenant context to a fresh tenant with no geo records; every
        // GIS model is tenant-scoped, so all layers come back empty.
        app(TenantContext::class)->setTenantId(999);

        $method = new ReflectionMethod(NocCommandCenter::class, 'getGisData');
        $method->setAccessible(true);
        /** @var array<string, Collection> $data */
        $data = $method->invoke(new NocCommandCenter);

        // getGisData() returns Collections that serialize to arrays for JSON.
        $this->assertIsArray($data);

        foreach (['zones', 'subzones', 'branches', 'distribution_boxes', 'olts', 'onus'] as $layer) {
            $this->assertArrayHasKey($layer, $data);
            // Empty Collection is iterable and empty
            $this->assertTrue(is_iterable($data[$layer]), "Layer {$layer} must be iterable");
            $this->assertEmpty($data[$layer], "Layer {$layer} should be empty for tenant with no geo data");
        }
    }

    private function makeActor(string $role, ?int $tenantId): User
    {
        $user = new User;
        $user->forceFill([
            'id' => random_int(100000, 999999),
            'name' => "{$role} Actor",
            'email' => Str::lower($role).'_'.Str::random(8).'@example.test',
            'role' => $role,
            'status' => 'active',
            'tenant_id' => $tenantId,
        ]);

        return $user;
    }
}
