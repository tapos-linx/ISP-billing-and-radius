<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\DistributionBox;
use App\Models\Subscriber;
use App\Models\SubscriberMoveHistory;
use App\Models\Subzone;
use App\Models\Zone;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * P0-4: Geographic Hierarchy Feature Tests
 *
 * Tests the Company -> Zone -> Subzone -> Branch -> Box -> Subscriber hierarchy
 * including port capacity/utilization and subscriber move history.
 */
class GeographicHierarchyFeatureTest extends TestCase
{
    use AuthenticatesApiUsers;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();

        // SuperAdmin passes both auth.token and every permission middleware.
        $this->withHeaders($this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN));
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    /** ---------------------- Zones ---------------------- */
    #[Test]
    public function user_can_list_zones(): void
    {
        $created = Zone::factory()->count(3)->create();

        $response = $this->getJson('/api/v1/geography/zones?per_page=100');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'data' => [
                    '*' => ['zone_id', 'code', 'name', 'description', 'status', 'meta'],
                ],
                'error',
                'meta',
            ])
            ->assertJsonPath('status', 'success');

        $returnedIds = array_column($response->json('data') ?? [], 'zone_id');
        foreach ($created as $zone) {
            $this->assertContains($zone->zone_id, $returnedIds);
        }
    }

    #[Test]
    public function user_can_create_zone(): void
    {
        $response = $this->postJson('/api/v1/geography/zones', [
            'code' => 'DHAKA_NORTH',
            'name' => 'Dhaka North',
            'description' => 'Northern Dhaka zone',
            'status' => 'active',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'status',
                'data' => ['zone_id', 'code', 'name', 'description', 'status', 'meta'],
                'error',
            ])
            ->assertJsonPath('status', 'success');
    }

    #[Test]
    public function user_can_show_zone(): void
    {
        $zone = Zone::factory()->create();

        $response = $this->getJson("/api/v1/geography/zones/{$zone->zone_id}");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'data' => ['zone_id', 'code', 'name', 'description', 'status', 'meta'],
                'error',
            ])
            ->assertJsonPath('status', 'success');
    }

    #[Test]
    public function user_can_update_zone(): void
    {
        $zone = Zone::factory()->create();

        $response = $this->putJson("/api/v1/geography/zones/{$zone->zone_id}", [
            'name' => 'Dhaka North Updated',
            'status' => 'inactive',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.name', 'Dhaka North Updated')
            ->assertJsonPath('data.status', 'inactive');
    }

    #[Test]
    public function user_can_delete_zone(): void
    {
        $zone = Zone::factory()->create();

        $response = $this->deleteJson("/api/v1/geography/zones/{$zone->zone_id}");

        $response->assertStatus(200)->assertJsonPath('status', 'deleted');
    }

    /** ---------------------- Subzones ---------------------- */
    #[Test]
    public function user_can_list_subzones(): void
    {
        $zone = Zone::factory()->create();
        Subzone::factory()->count(3)->create(['zone_id' => $zone->zone_id]);

        $response = $this->getJson("/api/v1/geography/subzones?zone_id={$zone->zone_id}");

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(3, 'data');
    }

    #[Test]
    public function user_can_create_subzone(): void
    {
        $zone = Zone::factory()->create();

        $response = $this->postJson('/api/v1/geography/subzones', [
            'zone_id' => $zone->zone_id,
            'code' => 'MIRPUR_10',
            'name' => 'Mirpur 10',
            'description' => 'Mirpur 10 subzone',
            'status' => 'active',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'status',
                'data' => ['subzone_id', 'tenant_id', 'zone_id', 'code', 'name', 'description', 'status', 'meta'],
                'error',
            ])
            ->assertJsonPath('status', 'success');
    }

    #[Test]
    public function user_can_show_subzone(): void
    {
        $subzone = Subzone::factory()->create();

        $response = $this->getJson("/api/v1/geography/subzones/{$subzone->subzone_id}");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'data' => ['subzone_id', 'tenant_id', 'zone_id', 'code', 'name', 'description', 'status', 'meta'],
                'error',
            ])
            ->assertJsonPath('status', 'success');
    }

    #[Test]
    public function user_can_update_subzone(): void
    {
        $subzone = Subzone::factory()->create();

        $response = $this->putJson("/api/v1/geography/subzones/{$subzone->subzone_id}", [
            'name' => 'Mirpur 10 Updated',
            'status' => 'inactive',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.name', 'Mirpur 10 Updated')
            ->assertJsonPath('data.status', 'inactive');
    }

    #[Test]
    public function user_can_delete_subzone(): void
    {
        $subzone = Subzone::factory()->create();

        $response = $this->deleteJson("/api/v1/geography/subzones/{$subzone->subzone_id}");

        $response->assertStatus(200)->assertJsonPath('status', 'deleted');
    }

    /** ---------------------- Branches ---------------------- */
    #[Test]
    public function user_can_list_branches(): void
    {
        $subzone = Subzone::factory()->create();
        Branch::factory()->count(3)->create(['subzone_id' => $subzone->subzone_id]);

        $response = $this->getJson("/api/v1/geography/branches?subzone_id={$subzone->subzone_id}");

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(3, 'data');
    }

    #[Test]
    public function user_can_create_branch(): void
    {
        $subzone = Subzone::factory()->create();

        $response = $this->postJson('/api/v1/geography/branches', [
            'subzone_id' => $subzone->subzone_id,
            'code' => 'BR_MIRPUR_DHANMONDI',
            'name' => 'Mirpur Dhaka Branch',
            'address' => 'Dhaka, Bangladesh',
            'phone' => '+8802xxxxxxxx',
            'email' => 'branch@example.com',
            'manager_name' => 'John Doe',
            'status' => 'active',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'status',
                'data' => ['branch_id', 'tenant_id', 'subzone_id', 'code', 'name', 'address', 'phone', 'email', 'manager_name', 'status', 'meta'],
                'error',
            ])
            ->assertJsonPath('status', 'success');
    }

    #[Test]
    public function user_can_show_branch(): void
    {
        $branch = Branch::factory()->create();

        $response = $this->getJson("/api/v1/geography/branches/{$branch->branch_id}");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'data' => ['branch_id', 'tenant_id', 'subzone_id', 'code', 'name', 'address', 'phone', 'email', 'manager_name', 'status', 'meta'],
                'error',
            ])
            ->assertJsonPath('status', 'success');
    }

    #[Test]
    public function user_can_update_branch(): void
    {
        $branch = Branch::factory()->create();

        $response = $this->putJson("/api/v1/geography/branches/{$branch->branch_id}", [
            'name' => 'Mirpur Dhaka Branch Updated',
            'status' => 'inactive',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.name', 'Mirpur Dhaka Branch Updated')
            ->assertJsonPath('data.status', 'inactive');
    }

    #[Test]
    public function user_can_delete_branch(): void
    {
        $branch = Branch::factory()->create();

        $response = $this->deleteJson("/api/v1/geography/branches/{$branch->branch_id}");

        $response->assertStatus(200)->assertJsonPath('status', 'deleted');
    }

    /** ---------------------- Distribution Boxes ---------------------- */
    #[Test]
    public function user_can_list_distribution_boxes(): void
    {
        $branch = Branch::factory()->create();
        DistributionBox::factory()->count(3)->create(['branch_id' => $branch->branch_id]);

        $response = $this->getJson("/api/v1/geography/boxes?branch_id={$branch->branch_id}");

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(3, 'data');
    }

    #[Test]
    public function user_can_create_distribution_box(): void
    {
        $branch = Branch::factory()->create();

        $response = $this->postJson('/api/v1/geography/boxes', [
            'branch_id' => $branch->branch_id,
            'code' => 'DB_MIRPUR_DHAN_001',
            'name' => 'Mirpur Distribution Box 1',
            'address' => 'Dhaka, Bangladesh',
            'total_ports' => 24,
            'box_type' => 'fiber',
            'status' => 'active',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'status',
                'data' => ['box_id', 'tenant_id', 'branch_id', 'code', 'name', 'address', 'total_ports', 'used_ports', 'reserved_ports', 'box_type', 'status', 'meta'],
                'error',
            ])
            ->assertJsonPath('status', 'success');
    }

    #[Test]
    public function user_can_show_distribution_box(): void
    {
        $box = DistributionBox::factory()->create();

        $response = $this->getJson("/api/v1/geography/boxes/{$box->box_id}");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'data' => ['box_id', 'tenant_id', 'branch_id', 'code', 'name', 'address', 'total_ports', 'used_ports', 'reserved_ports', 'box_type', 'status', 'meta'],
                'error',
            ])
            ->assertJsonPath('status', 'success');
    }

    #[Test]
    public function user_can_update_distribution_box(): void
    {
        $box = DistributionBox::factory()->create();

        $response = $this->putJson("/api/v1/geography/boxes/{$box->box_id}", [
            'name' => 'Mirpur Distribution Box 1 Updated',
            'total_ports' => 48,
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.name', 'Mirpur Distribution Box 1 Updated')
            ->assertJsonPath('data.total_ports', 48);
    }

    #[Test]
    public function user_can_delete_distribution_box(): void
    {
        $box = DistributionBox::factory()->create();

        $response = $this->deleteJson("/api/v1/geography/boxes/{$box->box_id}");

        $response->assertStatus(200)->assertJsonPath('status', 'deleted');
    }

    /** ---------------------- Box Port Allocation ---------------------- */
    #[Test]
    public function user_can_allocate_ports_to_box(): void
    {
        $box = DistributionBox::factory()->create(['total_ports' => 10]);

        $response = $this->postJson("/api/v1/geography/boxes/{$box->box_id}/allocate-ports", [
            'count' => 3,
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.used_ports', 3)
            ->assertJsonPath('data.meta.available_ports', 7);
    }

    #[Test]
    public function user_can_allocate_more_ports(): void
    {
        $box = DistributionBox::factory()->create(['total_ports' => 10]);

        // Allocate all 10 ports
        $this->postJson("/api/v1/geography/boxes/{$box->box_id}/allocate-ports", ['count' => 10]);

        // Try to allocate 1 more - should fail
        $response = $this->postJson("/api/v1/geography/boxes/{$box->box_id}/allocate-ports", [
            'count' => 1,
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('No available ports', (string) $response->json('message'));
    }

    #[Test]
    public function user_can_release_ports_from_box(): void
    {
        $box = DistributionBox::factory()->create(['total_ports' => 10]);

        // Allocate 5 ports
        $this->postJson("/api/v1/geography/boxes/{$box->box_id}/allocate-ports", ['count' => 5]);

        // Release 2 ports
        $response = $this->postJson("/api/v1/geography/boxes/{$box->box_id}/release-ports", [
            'count' => 2,
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.used_ports', 3)
            ->assertJsonPath('data.meta.available_ports', 7);
    }

    /** ---------------------- Subscriber Move History ---------------------- */
    #[Test]
    public function user_can_list_move_history(): void
    {
        $subscriber = Subscriber::factory()->create();

        SubscriberMoveHistory::factory()->create([
            'subscriber_id' => $subscriber->subscriber_id,
            'reason' => 'relocation',
        ]);

        $response = $this->getJson("/api/v1/geography/moves?subscriber_id={$subscriber->subscriber_id}");

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(1, 'data');
    }

    #[Test]
    public function user_can_create_move_history(): void
    {
        $subscriber = Subscriber::factory()->create();

        $response = $this->postJson('/api/v1/geography/moves', [
            'subscriber_id' => $subscriber->subscriber_id,
            'to_zone_id' => null,
            'to_subzone_id' => null,
            'to_branch_id' => null,
            'to_box_id' => null,
            'reason' => 'relocation',
            'notes' => 'Test relocation',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'status',
                'data' => ['move_id', 'tenant_id', 'subscriber_id', 'from_zone_id', 'from_subzone_id', 'from_branch_id', 'from_box_id', 'to_zone_id', 'to_subzone_id', 'to_branch_id', 'to_box_id', 'reason', 'reason_label', 'status', 'status_label', 'notes', 'requested_by_user_id', 'approved_by_user_id', 'scheduled_at', 'completed_at', 'created_at', 'updated_at'],
                'error',
            ])
            ->assertJsonPath('status', 'success');
    }

    #[Test]
    public function user_can_approve_move(): void
    {
        $subscriber = Subscriber::factory()->create();

        $move = SubscriberMoveHistory::factory()->create([
            'subscriber_id' => $subscriber->subscriber_id,
            'status' => 'pending',
            'reason' => 'relocation',
        ]);

        $response = $this->postJson("/api/v1/geography/moves/{$move->move_id}/approve");

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.status', 'approved');
    }

    #[Test]
    public function user_can_complete_move(): void
    {
        $subscriber = Subscriber::factory()->create();

        // Create an approved move
        $move = SubscriberMoveHistory::factory()->create([
            'subscriber_id' => $subscriber->subscriber_id,
            'status' => 'approved',
            'reason' => 'relocation',
        ]);

        $response = $this->postJson("/api/v1/geography/moves/{$move->move_id}/complete");

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.status', 'completed');
    }

    #[Test]
    public function user_can_cancel_move(): void
    {
        $subscriber = Subscriber::factory()->create();

        $move = SubscriberMoveHistory::factory()->create([
            'subscriber_id' => $subscriber->subscriber_id,
            'status' => 'pending',
            'reason' => 'relocation',
        ]);

        $response = $this->postJson("/api/v1/geography/moves/{$move->move_id}/cancel");

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.status', 'cancelled');
    }

    /** ---------------------- Subscriber Relocation ---------------------- */
    #[Test]
    public function user_can_relocate_subscriber(): void
    {
        // Create a full hierarchy: Zone -> Subzone -> Branch -> Box
        $zone = Zone::factory()->create();
        $subzone = Subzone::factory()->create(['zone_id' => $zone->zone_id]);
        $branch = Branch::factory()->create(['subzone_id' => $subzone->subzone_id]);
        $box = DistributionBox::factory()->create(['branch_id' => $branch->branch_id, 'total_ports' => 5]);

        // Create subscriber in the box
        $subscriber = Subscriber::factory()->create([
            'zone_id' => $zone->zone_id,
            'subzone_id' => $subzone->subzone_id,
            'branch_id' => $branch->branch_id,
            'box_id' => $box->box_id,
            'port_number' => 1,
        ]);

        // Create a move history (approved)
        $move = SubscriberMoveHistory::factory()->create([
            'subscriber_id' => $subscriber->subscriber_id,
            'to_zone_id' => $zone->zone_id,
            'to_subzone_id' => $subzone->subzone_id,
            'to_branch_id' => $branch->branch_id,
            'to_box_id' => $box->box_id,
            'reason' => 'relocation',
            'status' => 'approved',
        ]);

        $response = $this->postJson("/api/v1/geography/subscribers/{$subscriber->subscriber_id}/relocate", [
            'move_id' => $move->move_id,
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('status', 'relocated')
            ->assertJsonPath('location_path', function (string $actual) use ($subscriber): bool {
                PostgresTenantGuc::set((int) $subscriber->tenant_id);
                $expected = $subscriber->refresh()->load(['zone', 'subzone', 'branch', 'distributionBox'])->location_path;

                return $actual === $expected;
            });
    }

    #[Test]
    public function user_can_get_subscriber_location_path(): void
    {
        $zone = Zone::factory()->create();
        $subzone = Subzone::factory()->create(['zone_id' => $zone->zone_id]);
        $branch = Branch::factory()->create(['subzone_id' => $subzone->subzone_id]);
        $box = DistributionBox::factory()->create(['branch_id' => $branch->branch_id, 'total_ports' => 5]);

        $subscriber = Subscriber::factory()->create([
            'zone_id' => $zone->zone_id,
            'subzone_id' => $subzone->subzone_id,
            'branch_id' => $branch->branch_id,
            'box_id' => $box->box_id,
            'port_number' => 3,
        ]);

        $response = $this->getJson("/api/v1/geography/subscribers/{$subscriber->subscriber_id}");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'data' => ['subscriber_id', 'username', 'zone_id', 'subzone_id', 'branch_id', 'box_id', 'port_number', 'location_path', 'full_location'],
                'error',
            ])
            ->assertJsonPath('data.location_path', function (string $actual) use ($subscriber): bool {
                PostgresTenantGuc::set((int) $subscriber->tenant_id);
                $expected = $subscriber->load(['zone', 'subzone', 'branch', 'distributionBox'])->location_path;

                return $actual === $expected;
            });
    }
}
