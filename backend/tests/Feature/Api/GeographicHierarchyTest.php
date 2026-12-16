<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\DistributionBox;
use App\Models\Subscriber;
use App\Models\SubscriberMoveHistory;
use App\Models\Subzone;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Zone;
use App\Services\Rbac\RbacService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * P0-4: Geographic Hierarchy Feature Test
 *
 * Covers Zone, Subzone, Branch, DistributionBox CRUD, port capacity/utilization,
 * subscriber move history, and subscriber relocation across the hierarchy.
 *
 * @see \App\Http\Controllers\Api\V1\GeographicHierarchyController
 */
class GeographicHierarchyTest extends TestCase
{
    use AuthenticatesApiUsers;
    use DatabaseTransactions;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->headers = $this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN, 1);
    }

    /* ------------------------------------------------------------------ */
    /* Zones                                                              */
    /* ------------------------------------------------------------------ */

    public function test_can_list_zones(): void
    {
        Zone::withoutGlobalScopes()->create([
            'zone_id' => 100,
            'tenant_id' => 1,
            'code' => 'DHAKA_NORTH',
            'name' => 'Dhaka North Zone',
            'status' => 'active',
        ]);

        $response = $this->withHeaders($this->headers)
            ->getJson('/api/v1/geography/zones');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'status', 'data' => [
                '*' => ['zone_id', 'code', 'name', 'status', 'meta' => [
                    'total_ports', 'used_ports', 'available_ports', 'utilization_percentage',
                ]],
            ],
            'error', 'meta',
        ]);
        $this->assertCount(1, $response->json('data'));
    }

    public function test_can_create_zone(): void
    {
        $response = $this->withHeaders($this->headers)
            ->postJson('/api/v1/geography/zones', [
                'code' => 'CTG_SOUTH',
                'name' => 'Chittagong South Zone',
                'status' => 'active',
            ]);

        $response->assertStatus(201);
        $response->assertJsonStructure([
            'status', 'data' => ['zone_id', 'code', 'name', 'status', 'meta' => [
                'total_ports', 'used_ports', 'available_ports', 'utilization_percentage',
            ]],
            'error', 'meta',
        ]);
        $this->assertSame('CTG_SOUTH', $response->json('data.code'));
        $this->assertSame(1, $response->json('data.tenant_id'));

        $this->assertDatabaseHas('zones', [
            'zone_id' => $response->json('data.zone_id'),
            'tenant_id' => 1,
            'code' => 'CTG_SOUTH',
        ]);
    }

    public function test_can_show_zone_with_utilization(): void
    {
        $zone = Zone::withoutGlobalScopes()->create([
            'zone_id' => 200,
            'tenant_id' => 1,
            'code' => 'SYLHET',
            'name' => 'Sylhet Zone',
            'status' => 'active',
        ]);

        $response = $this->withHeaders($this->headers)
            ->getJson("/api/v1/geography/zones/{$zone->zone_id}");

        $response->assertStatus(200);
        $this->assertSame('SYLHET', $response->json('data.code'));
        $this->assertArrayHasKey('utilization_percentage', $response->json('meta'));
    }

    public function test_can_update_zone(): void
    {
        $zone = Zone::withoutGlobalScopes()->create([
            'zone_id' => 300,
            'tenant_id' => 1,
            'code' => 'RAJSHAHI',
            'name' => 'Rajshahi Zone',
            'status' => 'active',
        ]);

        $response = $this->withHeaders($this->headers)
            ->putJson("/api/v1/geography/zones/{$zone->zone_id}", [
                'name' => 'Rajshahi North Zone',
            ]);

        $response->assertStatus(200);
        $this->assertSame('Rajshahi North Zone', $response->json('data.name'));
        $this->assertDatabaseHas('zones', [
            'zone_id' => $zone->zone_id,
            'name' => 'Rajshahi North Zone',
        ]);
    }

    public function test_can_delete_zone(): void
    {
        $zone = Zone::withoutGlobalScopes()->create([
            'zone_id' => 400,
            'tenant_id' => 1,
            'code' => 'KHULNA',
            'name' => 'Khulna Zone',
            'status' => 'active',
        ]);

        $response = $this->withHeaders($this->headers)
            ->deleteJson("/api/v1/geography/zones/{$zone->zone_id}");

        $response->assertStatus(200);
        $this->assertDatabaseMissing('zones', ['zone_id' => $zone->zone_id]);
    }

    /* ------------------------------------------------------------------ */
    /* Subzones                                                           */
    /* ------------------------------------------------------------------ */

    public function test_can_create_subzone_under_zone(): void
    {
        $zone = Zone::withoutGlobalScopes()->create([
            'zone_id' => 500,
            'tenant_id' => 1,
            'code' => 'DHAKA',
            'name' => 'Dhaka Zone',
            'status' => 'active',
        ]);

        $response = $this->withHeaders($this->headers)
            ->postJson('/api/v1/geography/subzones', [
                'zone_id' => $zone->zone_id,
                'code' => 'MIRPUR_10',
                'name' => 'Mirpur-10 Subzone',
                'status' => 'active',
            ]);

        $response->assertStatus(201);
        $this->assertSame('MIRPUR_10', $response->json('data.code'));
        $this->assertSame($zone->zone_id, $response->json('data.zone_id'));
        $this->assertArrayHasKey('utilization_percentage', $response->json('meta'));
    }

    public function test_can_list_subzones_filtered_by_zone(): void
    {
        $zone = Zone::withoutGlobalScopes()->create([
            'zone_id' => 600,
            'tenant_id' => 1,
            'code' => 'BOGRA',
            'name' => 'Bogura Zone',
            'status' => 'active',
        ]);
        Subzone::withoutGlobalScopes()->create([
            'subzone_id' => 700,
            'tenant_id' => 1,
            'zone_id' => $zone->zone_id,
            'code' => 'SHERPUR',
            'name' => 'Sherpur Subzone',
            'status' => 'active',
        ]);

        $response = $this->withHeaders($this->headers)
            ->getJson('/api/v1/geography/subzones', ['query' => ['zone_id' => $zone->zone_id]]);

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
    }

    /* ------------------------------------------------------------------ */
    /* Branches                                                           */
    /* ------------------------------------------------------------------ */

    public function test_can_create_branch_under_subzone(): void
    {
        $zone = Zone::withoutGlobalScopes()->create([
            'zone_id' => 800,
            'tenant_id' => 1,
            'code' => 'COMILLA',
            'name' => 'Comilla Zone',
            'status' => 'active',
        ]);
        $subzone = Subzone::withoutGlobalScopes()->create([
            'subzone_id' => 900,
            'tenant_id' => 1,
            'zone_id' => $zone->zone_id,
            'code' => 'DEBIDWAR',
            'name' => 'Debidwar Subzone',
            'status' => 'active',
        ]);

        $response = $this->withHeaders($this->headers)
            ->postJson('/api/v1/geography/branches', [
                'subzone_id' => $subzone->subzone_id,
                'code' => 'BR_DEBIDWAR',
                'name' => 'Debidwar Branch',
                'address' => 'Debidwar, Comilla',
                'status' => 'active',
            ]);

        $response->assertStatus(201);
        $this->assertSame('BR_DEBIDWAR', $response->json('data.code'));
        $this->assertSame($subzone->subzone_id, $response->json('data.subzone_id'));
        $this->assertArrayHasKey('utilization_percentage', $response->json('meta'));
    }

    public function test_branch_show_includes_boxes_and_subscribers_counts(): void
    {
        $zone = Zone::withoutGlobalScopes()->create([
            'zone_id' => 1000,
            'tenant_id' => 1,
            'code' => 'FENI',
            'name' => 'Feni Zone',
            'status' => 'active',
        ]);
        $subzone = Subzone::withoutGlobalScopes()->create([
            'subzone_id' => 1100,
            'tenant_id' => 1,
            'zone_id' => $zone->zone_id,
            'code' => 'SONAGAZI',
            'name' => 'Sonagazi Subzone',
            'status' => 'active',
        ]);
        $branch = Branch::withoutGlobalScopes()->create([
            'branch_id' => 1200,
            'tenant_id' => 1,
            'subzone_id' => $subzone->subzone_id,
            'code' => 'BR_SONAGAZI',
            'name' => 'Sonagazi Branch',
            'status' => 'active',
        ]);

        $response = $this->withHeaders($this->headers)
            ->getJson("/api/v1/geography/branches/{$branch->branch_id}");

        $response->assertStatus(200);
        $this->assertSame('BR_SONAGAZI', $response->json('data.code'));
        $this->assertArrayHasKey('boxes_count', $response->json('meta'));
        $this->assertArrayHasKey('is_full', $response->json('meta'));
    }

    /* ------------------------------------------------------------------ */
    /* Distribution Boxes (port capacity/utilization)                     */
    /* ------------------------------------------------------------------ */

    public function test_can_create_distribution_box_with_ports(): void
    {
        $zone = Zone::withoutGlobalScopes()->create([
            'zone_id' => 1300,
            'tenant_id' => 1,
            'code' => 'NOAKHALI',
            'name' => 'Noakhali Zone',
            'status' => 'active',
        ]);
        $subzone = Subzone::withoutGlobalScopes()->create([
            'subzone_id' => 1400,
            'tenant_id' => 1,
            'zone_id' => $zone->zone_id,
            'code' => 'KABIRHAT',
            'name' => 'Kabirhat Subzone',
            'status' => 'active',
        ]);
        $branch = Branch::withoutGlobalScopes()->create([
            'branch_id' => 1500,
            'tenant_id' => 1,
            'subzone_id' => $subzone->subzone_id,
            'code' => 'BR_KABIRHAT',
            'name' => 'Kabirhat Branch',
            'status' => 'active',
        ]);

        $response = $this->withHeaders($this->headers)
            ->postJson('/api/v1/geography/boxes', [
                'branch_id' => $branch->branch_id,
                'code' => 'DB_KABIRHAT_001',
                'name' => 'Kabirhat Box 1',
                'total_ports' => 48,
                'used_ports' => 12,
                'reserved_ports' => 4,
                'box_type' => 'fiber',
                'status' => 'active',
            ]);

        $response->assertStatus(201);
        $this->assertSame('DB_KABIRHAT_001', $response->json('data.code'));
        $this->assertSame(48, $response->json('data.total_ports'));
        $this->assertSame(12, $response->json('data.used_ports'));
        $this->assertSame(4, $response->json('data.reserved_ports'));

        // Port capacity/utilization derived fields
        $this->assertSame(32, $response->json('meta.available_ports'));
        $this->assertSame(25.0, $response->json('meta.utilization_percentage'));
        $this->assertFalse($response->json('meta.is_full'));
        $this->assertFalse($response->json('meta.is_near_capacity'));
    }

    public function test_box_utilization_when_full(): void
    {
        $branch = $this->makeBranch();

        $box = DistributionBox::withoutGlobalScopes()->create([
            'box_id' => 9001,
            'tenant_id' => 1,
            'branch_id' => $branch->branch_id,
            'code' => 'DB_FULL',
            'name' => 'Full Box',
            'total_ports' => 24,
            'used_ports' => 24,
            'reserved_ports' => 0,
            'box_type' => 'fiber',
            'status' => 'active',
        ]);

        $response = $this->withHeaders($this->headers)
            ->getJson("/api/v1/geography/boxes/{$box->box_id}");

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('meta.available_ports'));
        $this->assertSame(100.0, $response->json('meta.utilization_percentage'));
        $this->assertTrue($response->json('meta.is_full'));
        $this->assertTrue($response->json('meta.is_near_capacity'));
    }

    public function test_can_allocate_and_release_box_ports(): void
    {
        $branch = $this->makeBranch();
        $box = DistributionBox::withoutGlobalScopes()->create([
            'box_id' => 9002,
            'tenant_id' => 1,
            'branch_id' => $branch->branch_id,
            'code' => 'DB_ALLOC',
            'name' => 'Alloc Box',
            'total_ports' => 10,
            'used_ports' => 5,
            'reserved_ports' => 0,
            'box_type' => 'fiber',
            'status' => 'active',
        ]);

        // Allocate 2 ports -> used 7, available 3
        $allocResp = $this->withHeaders($this->headers)
            ->postJson("/api/v1/geography/boxes/{$box->box_id}/allocate-ports", ['count' => 2]);
        $allocResp->assertStatus(200);
        $this->assertSame(7, $allocResp->json('data.used_ports'));
        $this->assertSame(3, $allocResp->json('meta.available_ports'));

        // Release 1 port -> used 6, available 4
        $releaseResp = $this->withHeaders($this->headers)
            ->postJson("/api/v1/geography/boxes/{$box->box_id}/release-ports", ['count' => 1]);
        $releaseResp->assertStatus(200);
        $this->assertSame(6, $releaseResp->json('data.used_ports'));
        $this->assertSame(4, $releaseResp->json('meta.available_ports'));
    }

    public function test_cannot_allocate_ports_when_insufficient(): void
    {
        $branch = $this->makeBranch();
        $box = DistributionBox::withoutGlobalScopes()->create([
            'box_id' => 9003,
            'tenant_id' => 1,
            'branch_id' => $branch->branch_id,
            'code' => 'DB_SMALL',
            'name' => 'Small Box',
            'total_ports' => 4,
            'used_ports' => 4,
            'reserved_ports' => 0,
            'box_type' => 'fiber',
            'status' => 'active',
        ]);

        $resp = $this->withHeaders($this->headers)
            ->postJson("/api/v1/geography/boxes/{$box->box_id}/allocate-ports", ['count' => 1]);
        $resp->assertStatus(422);
    }

    /* ------------------------------------------------------------------ */
    /* Subscriber Move History                                            */
    /* ------------------------------------------------------------------ */

    public function test_can_create_subscriber_move_history(): void
    {
        $subscriber = $this->makeSubscriber();
        $fromBox = $this->makeBox('DB_FROM');
        $toBox = $this->makeBox('DB_TO');

        $response = $this->withHeaders($this->headers)
            ->postJson('/api/v1/geography/moves', [
                'subscriber_id' => $subscriber->subscriber_id,
                'from_box_id' => $fromBox->box_id,
                'to_box_id' => $toBox->box_id,
                'reason' => 'relocation',
                'notes' => 'Customer moved to new area',
            ]);

        $response->assertStatus(201);
        $this->assertSame($subscriber->subscriber_id, $response->json('data.subscriber_id'));
        $this->assertSame('relocation', $response->json('data.reason'));
        $this->assertSame('Customer Relocation', $response->json('data.reason_label'));
        $this->assertSame('pending', $response->json('data.status'));
        $this->assertTrue($response->json('meta.is_pending'));
        $this->assertDatabaseHas('subscriber_move_history', [
            'subscriber_id' => $subscriber->subscriber_id,
            'reason' => 'relocation',
        ]);
    }

    public function test_can_approve_and_complete_move(): void
    {
        $subscriber = $this->makeSubscriber();
        $toBox = $this->makeBox('DB_TO_COMPLETE');

        $move = SubscriberMoveHistory::withoutGlobalScopes()->create([
            'move_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'subscriber_id' => $subscriber->subscriber_id,
            'to_box_id' => $toBox->box_id,
            'reason' => 'relocation',
            'status' => 'pending',
        ]);

        $approveResp = $this->withHeaders($this->headers)
            ->postJson("/api/v1/geography/moves/{$move->move_id}/approve");
        $approveResp->assertStatus(200);
        $this->assertSame('approved', $approveResp->json('data.status'));

        $completeResp = $this->withHeaders($this->headers)
            ->postJson("/api/v1/geography/moves/{$move->move_id}/complete");
        $completeResp->assertStatus(200);
        $this->assertSame('completed', $completeResp->json('data.status'));
        $this->assertTrue($completeResp->json('meta.is_completed'));
    }

    public function test_can_cancel_pending_move(): void
    {
        $move = SubscriberMoveHistory::withoutGlobalScopes()->create([
            'move_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'subscriber_id' => $this->makeSubscriber()->subscriber_id,
            'reason' => 'relocation',
            'status' => 'pending',
        ]);

        $resp = $this->withHeaders($this->headers)
            ->postJson("/api/v1/geography/moves/{$move->move_id}/cancel");
        $resp->assertStatus(200);
        $this->assertSame('cancelled', $resp->json('data.status'));
    }

    public function test_can_relocate_subscriber_using_approved_move(): void
    {
        $subscriber = $this->makeSubscriber();
        $toBox = $this->makeBox('DB_RELOCATE');

        $move = SubscriberMoveHistory::withoutGlobalScopes()->create([
            'move_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'subscriber_id' => $subscriber->subscriber_id,
            'to_box_id' => $toBox->box_id,
            'reason' => 'relocation',
            'status' => 'approved',
        ]);

        $resp = $this->withHeaders($this->headers)
            ->postJson("/api/v1/geography/subscribers/{$subscriber->subscriber_id}/relocate", [
                'move_id' => $move->move_id,
            ]);
        $resp->assertStatus(200);
        $this->assertSame('relocated', $resp->json('status'));
        $this->assertSame($toBox->box_id, $resp->json('subscriber.box_id'));
        $this->assertDatabaseHas('subscriber_move_history', [
            'move_id' => $move->move_id,
            'status' => 'completed',
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Tenant isolation                                                   */
    /* ------------------------------------------------------------------ */

    public function test_tenant2_actor_cannot_see_tenant1_zone(): void
    {
        Zone::withoutGlobalScopes()->create([
            'zone_id' => 5000,
            'tenant_id' => 1,
            'code' => 'T1_ZONE',
            'name' => 'Tenant 1 Zone',
            'status' => 'active',
        ]);

        $tenant2Headers = $this->apiAuthHeaders(RbacService::ROLE_RESELLER_AGENT, 2);

        $resp = $this->withHeaders($tenant2Headers)
            ->getJson('/api/v1/geography/zones/5000');

        // Cross-tenant record is out of scope: blocked, never 200.
        $this->assertNotSame(200, $resp->status());
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                            */
    /* ------------------------------------------------------------------ */

    private function makeBranch(): Branch
    {
        $zone = Zone::withoutGlobalScopes()->create([
            'zone_id' => 7000 + rand(1, 9999),
            'tenant_id' => 1,
            'code' => 'BRZ_'.Str::upper(Str::random(4)),
            'name' => 'Helper Zone',
            'status' => 'active',
        ]);
        $subzone = Subzone::withoutGlobalScopes()->create([
            'subzone_id' => 8000 + rand(1, 9999),
            'tenant_id' => 1,
            'zone_id' => $zone->zone_id,
            'code' => 'SBZ_'.Str::upper(Str::random(4)),
            'name' => 'Helper Subzone',
            'status' => 'active',
        ]);

        return Branch::withoutGlobalScopes()->create([
            'branch_id' => 90000 + rand(1, 99999),
            'tenant_id' => 1,
            'subzone_id' => $subzone->subzone_id,
            'code' => 'BR_'.Str::upper(Str::random(4)),
            'name' => 'Helper Branch',
            'status' => 'active',
        ]);
    }

    private function makeBox(string $code): DistributionBox
    {
        $branch = $this->makeBranch();

        return DistributionBox::withoutGlobalScopes()->create([
            'box_id' => 50000 + rand(1, 99999),
            'tenant_id' => 1,
            'branch_id' => $branch->branch_id,
            'code' => $code.'_'.Str::upper(Str::random(4)),
            'name' => 'Helper Box',
            'total_ports' => 24,
            'used_ports' => 0,
            'reserved_ports' => 0,
            'box_type' => 'fiber',
            'status' => 'active',
        ]);
    }

    private function makeSubscriber(): Subscriber
    {
        return Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'username' => 'geo_sub_'.Str::lower(Str::random(8)),
            'status' => 'active',
        ]);
    }
}
