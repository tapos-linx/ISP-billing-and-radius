<?php

declare(strict_types=1);

namespace Tests\Feature\FieldOps;

use App\Http\Controllers\Api\V1\NetworkAndFieldIntelligenceController;
use App\Models\FieldTechnician;
use App\Models\InventoryItem;
use App\Models\InventoryWarehouse;
use App\Models\MobileSyncEvent;
use App\Models\Onu;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * Verifies real DB-backed, idempotent, fail-closed tenant-scoped behavior for
 * all 3 Part 5 P0 #8 field-mobile endpoints: scan-qr, nearest-technician, sync-offline.
 */
class FieldMobileEndpointsTest extends TestCase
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
        Auth::forgetUser();
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    private function setRlsTenant(int $tenantId): void
    {
        DB::select("SELECT set_config('app.current_tenant_id', ?, true)", [(string) $tenantId]);
    }

    private function makeTechnician(int $tenantId, string $status = 'available', ?float $lat = 23.7940, ?float $lng = 90.4070, string $name = 'Tech'): FieldTechnician
    {
        $this->setRlsTenant($tenantId);

        /** @var FieldTechnician $tech */
        $tech = FieldTechnician::withoutGlobalScopes()->create([
            'technician_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'name' => $name,
            'phone' => '+88017'.random_int(10000000, 99999999),
            'zone' => 'Dhaka-North',
            'status' => $status,
            'current_lat' => $lat,
            'current_lng' => $lng,
        ]);

        return $tech;
    }

    private function makeWarehouse(int $tenantId): InventoryWarehouse
    {
        $this->setRlsTenant($tenantId);

        /** @var InventoryWarehouse $wh */
        $wh = InventoryWarehouse::withoutGlobalScopes()->create([
            'warehouse_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'name' => "Field Mobile WH T{$tenantId}-".Str::random(4),
            'location' => 'Dhaka',
        ]);

        return $wh;
    }

    #[Test]
    public function unauthenticated_requests_return_401_on_all_field_mobile_routes(): void
    {
        $techId = (string) Str::uuid();

        $this->postJson('/api/v1/field-mobile/scan-qr', [
            'qr_token' => 'ASSET:ONU:SN123',
            'technician_id' => $techId,
        ])->assertStatus(401);

        $this->postJson('/api/v1/field-mobile/nearest-technician', [
            'lat' => 23.7937,
            'lng' => 90.4066,
        ])->assertStatus(401);

        $this->postJson('/api/v1/field-mobile/sync-offline', [
            'technician_id' => $techId,
            'device_uuid' => 'DEV-UNAUTH',
            'events' => [['event_type' => 'ping']],
        ])->assertStatus(401);
    }

    #[Test]
    public function unauthorized_roles_and_null_tenant_users_fail_closed_with_403(): void
    {
        $techId = (string) Str::uuid();
        $deniedRoles = [
            RbacService::ROLE_RESELLER_AGENT,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
            RbacService::ROLE_HR_MANAGER,
        ];

        foreach ($deniedRoles as $role) {
            $headers = $this->apiAuthHeaders($role, 1);

            $this->postJson('/api/v1/field-mobile/scan-qr', [
                'qr_token' => 'ASSET:ONU:SN123',
                'technician_id' => $techId,
            ], $headers)->assertStatus(403);

            $this->postJson('/api/v1/field-mobile/nearest-technician', [
                'lat' => 23.7937,
                'lng' => 90.4066,
            ], $headers)->assertStatus(403);

            $this->postJson('/api/v1/field-mobile/sync-offline', [
                'technician_id' => $techId,
                'device_uuid' => 'DEV-DENIED',
                'events' => [['event_type' => 'ping']],
            ], $headers)->assertStatus(403);
        }

        $nullTenantAdmin = new User;
        $nullTenantAdmin->forceFill([
            'id' => random_int(100000, 999999),
            'name' => 'Null Tenant Admin',
            'email' => 'null.'.Str::random(6).'@example.isp',
            'role' => RbacService::ROLE_TENANT_ADMIN,
            'tenant_id' => null,
            'status' => 'active',
        ]);
        Auth::setUser($nullTenantAdmin);

        $controller = app(NetworkAndFieldIntelligenceController::class);
        $nullCalls = [
            fn () => $controller->scanAssetQr(Request::create('/api/v1/field-mobile/scan-qr', 'POST', [
                'qr_token' => 'ASSET:ONU:SN123',
                'technician_id' => $techId,
            ])),
            fn () => $controller->findNearestTechnician(Request::create('/api/v1/field-mobile/nearest-technician', 'POST', [
                'lat' => 23.7937,
                'lng' => 90.4066,
            ])),
            fn () => $controller->syncOfflineEvents(Request::create('/api/v1/field-mobile/sync-offline', 'POST', [
                'technician_id' => $techId,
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
    }

    #[Test]
    public function scan_qr_verifies_inventory_and_onu_fallback_and_blocks_cross_tenant_access(): void
    {
        $techT1 = $this->makeTechnician(1, 'available', 23.80, 90.40, 'Tech T1');
        $techT2 = $this->makeTechnician(2, 'available', 23.80, 90.40, 'Tech T2');
        $whT1 = $this->makeWarehouse(1);
        $whT2 = $this->makeWarehouse(2);

        $invSerialT1 = 'ZTEG'.strtoupper(Str::random(8));
        $invSerialT2 = 'ZTEG'.strtoupper(Str::random(8));
        $onuSerialT1 = 'HWTC'.strtoupper(Str::random(8));
        $onuSerialT2 = 'HWTC'.strtoupper(Str::random(8));

        $this->setRlsTenant(1);
        $invT1 = InventoryItem::withoutGlobalScopes()->create([
            'item_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'warehouse_id' => $whT1->warehouse_id,
            'serial_number' => $invSerialT1,
            'model' => 'ZTE F660',
            'item_type' => 'onu',
            'status' => 'in_stock',
            'unit_cost_bdt' => 2000.00,
            'created_at' => Carbon::now(),
        ]);
        $onuT1 = Onu::withoutGlobalScopes()->create([
            'onu_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'olt_id' => (string) Str::uuid(),
            'subscriber_id' => (string) Str::uuid(),
            'pon_port' => 1,
            'onu_index' => 5,
            'serial_number' => $onuSerialT1,
            'vlan_id' => 110,
            'status' => 'online',
            'rx_power_dbm' => -19.25,
            'tx_power_dbm' => 2.10,
            'distance_m' => 1200,
            'created_at' => Carbon::now(),
        ]);

        $this->setRlsTenant(2);
        InventoryItem::withoutGlobalScopes()->create([
            'item_id' => (string) Str::uuid(),
            'tenant_id' => 2,
            'warehouse_id' => $whT2->warehouse_id,
            'serial_number' => $invSerialT2,
            'model' => 'ZTE F670',
            'item_type' => 'onu',
            'status' => 'in_stock',
            'unit_cost_bdt' => 2200.00,
            'created_at' => Carbon::now(),
        ]);
        Onu::withoutGlobalScopes()->create([
            'onu_id' => (string) Str::uuid(),
            'tenant_id' => 2,
            'olt_id' => (string) Str::uuid(),
            'subscriber_id' => (string) Str::uuid(),
            'pon_port' => 2,
            'onu_index' => 7,
            'serial_number' => $onuSerialT2,
            'vlan_id' => 220,
            'status' => 'online',
            'rx_power_dbm' => -20.50,
            'tx_power_dbm' => 1.90,
            'distance_m' => 950,
            'created_at' => Carbon::now(),
        ]);

        $nocT1 = $this->apiAuthHeaders(RbacService::ROLE_NOC_ENGINEER, 1);

        // 1. Inventory item match via ASSET:ONU prefix
        $invResp = $this->postJson('/api/v1/field-mobile/scan-qr', [
            'qr_token' => "ASSET:ONU:{$invSerialT1}",
            'technician_id' => $techT1->technician_id,
        ], $nocT1)->assertStatus(200);
        $this->assertTrue($invResp->json('data.verified'));
        $this->assertSame('inventory_item', $invResp->json('data.asset_source'));
        $this->assertSame($invT1->item_id, $invResp->json('data.item_id'));

        // 2. Deployed ONU fallback via raw serial
        $onuResp = $this->postJson('/api/v1/field-mobile/scan-qr', [
            'qr_token' => $onuSerialT1,
            'technician_id' => $techT1->technician_id,
        ], $nocT1)->assertStatus(200);
        $this->assertTrue($onuResp->json('data.verified'));
        $this->assertSame('onu', $onuResp->json('data.asset_source'));
        $this->assertSame($onuT1->onu_id, $onuResp->json('data.onu_id'));

        // 3. Cross-tenant inventory & ONU serials are NOT visible
        $this->postJson('/api/v1/field-mobile/scan-qr', [
            'qr_token' => $invSerialT2,
            'technician_id' => $techT1->technician_id,
        ], $nocT1)->assertStatus(200)
            ->assertJsonPath('data.verified', false)
            ->assertJsonPath('data.status', 'not_found');

        $this->postJson('/api/v1/field-mobile/scan-qr', [
            'qr_token' => $onuSerialT2,
            'technician_id' => $techT1->technician_id,
        ], $nocT1)->assertStatus(200)
            ->assertJsonPath('data.verified', false)
            ->assertJsonPath('data.status', 'not_found');

        // 4. Empty serial after prefix returns invalid_token
        $this->postJson('/api/v1/field-mobile/scan-qr', [
            'qr_token' => 'ASSET:ONU:   ',
            'technician_id' => $techT1->technician_id,
        ], $nocT1)->assertStatus(200)
            ->assertJsonPath('data.verified', false)
            ->assertJsonPath('data.status', 'invalid_token');

        // 5. Cross-tenant technician_id and unknown technician_id fail closed (403)
        $this->postJson('/api/v1/field-mobile/scan-qr', [
            'qr_token' => $invSerialT1,
            'technician_id' => $techT2->technician_id,
        ], $nocT1)->assertStatus(403);

        $this->postJson('/api/v1/field-mobile/scan-qr', [
            'qr_token' => $invSerialT1,
            'technician_id' => (string) Str::uuid(),
        ], $nocT1)->assertStatus(403);
    }

    #[Test]
    public function sync_offline_is_idempotent_persists_real_rows_and_blocks_cross_tenant_collisions(): void
    {
        $techT1 = $this->makeTechnician(1, 'available', 23.80, 90.40, 'Sync Tech T1');
        $techT2 = $this->makeTechnician(2, 'available', 23.80, 90.40, 'Sync Tech T2');
        $deviceUuid = 'DEV-TEST-'.Str::upper(Str::random(6));
        $nocT1 = $this->apiAuthHeaders(RbacService::ROLE_NOC_ENGINEER, 1);
        $nocT2 = $this->apiAuthHeaders(RbacService::ROLE_NOC_ENGINEER, 2);

        $orderId = (string) Str::uuid();
        $firstSync = $this->postJson('/api/v1/field-mobile/sync-offline', [
            'technician_id' => $techT1->technician_id,
            'device_uuid' => $deviceUuid,
            'events' => [
                [
                    'event_type' => 'splice_photo_upload',
                    'event_data' => ['closure_id' => 'FAT-12', 'note' => 'completed'],
                ],
                [
                    'client_event_id' => 'offline-signoff-001',
                    'event_type' => 'customer_sign_off',
                    'event_data' => ['order_id' => $orderId, 'signed' => true],
                ],
            ],
        ], $nocT1)->assertStatus(201);

        $this->assertSame('success', $firstSync->json('status'));
        $this->assertSame(2, $firstSync->json('synced_count'));
        $this->assertSame(0, $firstSync->json('duplicate_count'));
        $firstIds = $firstSync->json('event_ids');
        $this->assertCount(2, $firstIds);

        // Retry with reordered JSON keys + mutated payload on client_event_id -> 0 new inserts
        $retrySync = $this->postJson('/api/v1/field-mobile/sync-offline', [
            'technician_id' => $techT1->technician_id,
            'device_uuid' => $deviceUuid,
            'events' => [
                [
                    'event_type' => 'splice_photo_upload',
                    'event_data' => ['note' => 'completed', 'closure_id' => 'FAT-12'],
                ],
                [
                    'client_event_id' => 'offline-signoff-001',
                    'event_type' => 'customer_sign_off',
                    'event_data' => ['order_id' => $orderId, 'signed' => true, 'retry' => true],
                ],
            ],
        ], $nocT1)->assertStatus(201);

        $this->assertSame(0, $retrySync->json('synced_count'));
        $this->assertSame(2, $retrySync->json('duplicate_count'));
        $this->assertSame($firstIds, $retrySync->json('event_ids'));

        PostgresTenantGuc::set(1);
        $this->assertSame(
            2,
            MobileSyncEvent::withoutGlobalScopes()
                ->where('tenant_id', 1)
                ->where('device_uuid', $deviceUuid)
                ->count()
        );

        // Cross-tenant technician_id fails closed (403)
        $this->postJson('/api/v1/field-mobile/sync-offline', [
            'technician_id' => $techT2->technician_id,
            'device_uuid' => $deviceUuid,
            'events' => [['event_type' => 'ping']],
        ], $nocT1)->assertStatus(403);

        // Cross-tenant explicit event_id collision fails closed (403) without overwriting Tenant 1 row
        $this->postJson('/api/v1/field-mobile/sync-offline', [
            'technician_id' => $techT2->technician_id,
            'device_uuid' => 'DEV-T2-EVIL',
            'events' => [[
                'event_id' => $firstIds[0],
                'event_type' => 'tamper',
                'event_data' => ['hijacked' => true],
            ]],
        ], $nocT2)->assertStatus(403);

        PostgresTenantGuc::set(1);
        $preserved = MobileSyncEvent::withoutGlobalScopes()->where('event_id', $firstIds[0])->firstOrFail();
        $this->assertSame(1, (int) $preserved->tenant_id);
        $this->assertSame('splice_photo_upload', $preserved->event_type);
    }

    #[Test]
    public function nearest_technician_uses_real_haversine_distance_and_enforces_tenant_isolation(): void
    {
        $uniqueTenant = 94821;
        $this->setRlsTenant($uniqueTenant);
        $nocIsolated = $this->apiAuthHeaders(RbacService::ROLE_NOC_ENGINEER, $uniqueTenant);

        // Empty tenant returns null
        $this->postJson('/api/v1/field-mobile/nearest-technician', [
            'lat' => 23.7937,
            'lng' => 90.4066,
        ], $nocIsolated)->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data', null);

        // Reset auth/context before seeding cross-tenant fixtures via Eloquent
        Auth::forgetUser();
        app(TenantContext::class)->reset();

        // Closer but BUSY/on_job tech (should be skipped)
        $this->makeTechnician($uniqueTenant, 'on_job', 23.7937, 90.4066, 'Busy Exact Match');
        // Closer but OTHER tenant (should be skipped)
        $this->makeTechnician($uniqueTenant + 1, 'available', 23.7937, 90.4066, 'Other Tenant Tech');
        // Available without GPS (should be skipped)
        $this->makeTechnician($uniqueTenant, 'available', null, null, 'No GPS Tech');
        // Available farther tech
        $this->makeTechnician($uniqueTenant, 'available', 23.8500, 90.4500, 'Farther Available');
        // Available closer tech (~0.5 km away)
        $nearest = $this->makeTechnician($uniqueTenant, 'available', 23.7980, 90.4080, 'Nearest Available');

        $resp = $this->postJson('/api/v1/field-mobile/nearest-technician', [
            'lat' => 23.7937,
            'lng' => 90.4066,
        ], $nocIsolated)->assertStatus(200);

        $this->assertSame($nearest->technician_id, $resp->json('data.technician_id'));
        $this->assertSame('Nearest Available', $resp->json('data.name'));
        $this->assertGreaterThan(0.0, $resp->json('data.distance_km'));
        $this->assertLessThan(1.0, $resp->json('data.distance_km'));
        $this->assertGreaterThanOrEqual(5, $resp->json('data.estimated_eta_minutes'));

        // Invalid coordinates rejected (422) and cross-tenant tenant_id rejected (403)
        $this->postJson('/api/v1/field-mobile/nearest-technician', [
            'lat' => 95.0,
            'lng' => 90.4066,
        ], $nocIsolated)->assertStatus(422);

        $this->postJson('/api/v1/field-mobile/nearest-technician', [
            'tenant_id' => $uniqueTenant + 1,
            'lat' => 23.7937,
            'lng' => 90.4066,
        ], $nocIsolated)->assertStatus(403);
    }
}
