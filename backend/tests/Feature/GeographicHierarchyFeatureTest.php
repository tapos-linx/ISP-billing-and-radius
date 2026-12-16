<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\DistributionBox;
use App\Models\Subscriber;
use App\Models\Subzone;
use App\Models\Zone;
use App\Services\Rbac\RbacService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * P0-4: Geographic Hierarchy Feature Tests
 *
 * Tests the Company -> Zone -> Subzone -> Branch -> Box -> Subscriber hierarchy
 * including port capacity/utilization and subscriber move history.
 *
 * @uses RefreshDatabase
 */
class GeographicHierarchyFeatureTest extends TestCase
{
    use RefreshDatabase;
    use AuthenticatesApiUsers;

    protected function setUp(): void
    {
        parent::setUp();

        // SuperAdmin passes both auth.token and every permission middleware.
        $this->withHeaders($this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN));
    }

    /** ---------------------- Zones ---------------------- */

    /** @test */
    public function user_can_list_zones()
    {
        Zone::factory()->count(3)->create();

        $response = $this->getJson('/api/v1/geography/zones');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'data' => ['*', 'zone_id', 'code', 'name', 'description', 'status', 'meta'],
                'error',
                'meta',
            ])
            ->assertJson('status', 'success')
            ->assertCount(3, 'data');
    }

    /** @test */
    public function user_can_create_zone()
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
            ->assertJson('status', 'success');
    }

    /** @test */
    public function user_can_show_zone()
    {
        $zone = Zone::factory()->create();

        $response = $this->getJson("/api/v1/geography/zones/{$zone->zone_id}");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'data' => ['zone_id', 'code', 'name', 'description', 'status', 'meta'],
                'error',
            ])
            ->assertJson('status', 'success');
    }

    /** @test */
    public function user_can_update_zone()
    {
        $zone = Zone::factory()->create();

        $response = $this->putJson("/api/v1/geography/zones/{$zone->zone_id}", [
            'name' => 'Dhaka North Updated',
            'status' => 'inactive',
        ]);

        $response->assertStatus(200)
            ->assertJson('data.name', 'Dhaka North Updated')
            ->assertJson('data.status', 'inactive');
    }

    /** @test */
    public function user_can_delete_zone()
    {
        $zone = Zone::factory()->create();

        $response = $this->deleteJson("/api/v1/geography/zones/{$zone->zone_id}");

        $response->assertStatus(200)->assertJson('status', 'deleted');
    }

    /** ---------------------- Subzones ---------------------- */

    /** @test */
    public function user_can_list_subzones()
    {
        $zone = Zone::factory()->create();
        Subzone::factory()->count(3)->create(['zone_id' => $zone->zone_id]);

        $response = $this->getJson("/api/v1/geography/subzones?zone_id={$zone->zone_id}");

        $response->assertStatus(200)
            ->assertJson('status', 'success')
            ->assertCount(3, 'data');
    }

    /** @test */
    public function user_can_create_subzone()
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
            ->assertJson('status', 'success');
    }

    /** @test */
    public function user_can_show_subzone()
    {
        $subzone = Subzone::factory()->create();

        $response = $this->getJson("/api/v1/geography/subzones/{$subzone->subzone_id}");

        $response->AssertStatus(200)
            ->assertJsonStructure([
                'status',
                'data' => ['subzone_id', 'tenant_id', 'zone_id', 'code', 'name', 'description', 'status', 'meta'],
                'error',
            ])
            ->assertJson('status', 'success');
    }

    /** @test */
    public function user_can_update_subzone()
    {
        $subzone = Subzone::factory()->create();

        $response = $this->putJson("/api/v1/geography/subzones/{$subzone->subzone_id}", [
            'name' => 'Mirpur 10 Updated',
            'status' => 'inactive',
        ]);

        $response->assertStatus(200)
            ->assertJson('data.name', 'Mirpur 10 Updated')
            ->assertJson('data.status', 'inactive');
    }

    /** @test */
    public function user_can_delete_subzone()
    {
        $subzone = Subzone::factory()->create();

        $response = $this->deleteJson("/api/v1/geography/subzones/{$subzone->subzone_id}");

        $response->assertStatus(200)->assertJson('status', 'deleted');
    }

    /** ---------------------- Branches ---------------------- */

    /** @test */
    public function user_can_list_branches()
    {
        $subzone = Subzone::factory()->create();
        Branch::factory()->count(3)->create(['subzone_id' => $subzone->subzone_id]);

        $response = $this->getJson("/api/v1/geography/branches?subzone_id={$subzone->subzone_id}");

        $response->assertStatus(200)
            ->assertJson('status', 'success')
            ->assertCount(3, 'data');
    }

    /** @test */
    public function user_can_create_branch()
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
            ->assertJson('status', 'success');
    }

    /** @test */
    public function user_can_show_branch()
    {
        $branch = Branch::factory()->create();

        $response = $this->getJson("/api/v1/geography/branches/{$branch->branch_id}");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'data' => ['branch_id', 'tenant_id', 'subzone_id', 'code', 'name', 'address', 'phone', 'email', 'manager_name', 'status', 'meta'],
                'error',
            ])
            ->assertJson('status', 'success');
    }

    /** @test */
    public function user_can_update_branch()
    {
        $branch = Branch::factory()->create();

        $response = $this->putJson("/api/v1/geography/branches/{$branch->branch_id}", [
            'name' => 'Mirpur Dhaka Branch Updated',
            'status' => 'inactive',
        ]);

        $response->assertStatus(200)
            ->assertJson('data.name', 'Mirpur Dhaka Branch Updated')
            ->assertJson('data.status', 'inactive');
    }

    /** @test */
    public function user_can_delete_branch()
    {
        $branch = Branch::factory()->create();

        $response = $this->deleteJson("/api/v1/geography/branches/{$branch->branch_id}");

        $response->assertStatus(200)->assertJson('status', 'deleted');
    }

    /** ---------------------- Distribution Boxes ---------------------- */

    /** @test */
    public function user_can_list_distribution_boxes()
    {
        $branch = Branch::factory()->create();
        DistributionBox::factory()->count(3)->create(['branch_id' => $branch->branch_id]);

        $response = $this->getJson("/api/v1/geography/boxes?branch_id={$branch->branch_id}");

        $response->assertStatus(200)
            ->assertJson('status', 'success')
            ->assertCount(3, 'data');
    }

    /** @test */
    public function user_can_create_distribution_box()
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
            ->assertJson('status', 'success');
    }

    /** @test */
    public function user_can_show_distribution_box()
    {
        $box = DistributionBox::factory()->create();

        $response = $this->getJson("/api/v1/geography/boxes/{$box->box_id}");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'data' => ['box_id', 'tenant_id', 'branch_id', 'code', 'name', 'address', 'total_ports', 'used_ports', 'reserved_ports', 'box_type', 'status', 'meta'],
                'error',
            ])
            ->assertJson('status', 'success');
    }

    /** @test */
    public function user_can_update_distribution_box()
    {
        $box = DistributionBox::factory()->create();

        $response = $this->putJson("/api/v1/geography/boxes/{$box->box_id}", [
            'name' => 'Mirpur Distribution Box 1 Updated',
            'total_ports' => 48,
        ]);

        $response->assertStatus(200)
            ->assertJson('data.name', 'Mirpur Distribution Box 1 Updated')
            ->assertJson('data.total_ports', 48);
    }

    /** @test */
    public function user_can_delete_distribution_box()
    {
        $box = DistributionBox::factory()->create();

        $response = $this->deleteJson("/api/v1/geography/boxes/{$box->box_id}");

        $response->assertStatus(200)->assertJson('status', 'deleted');
    }

    /** ---------------------- Box Port Allocation ---------------------- */

    /** @test */
    public function user_can_allocate_ports_to_box()
    {
        $box = DistributionBox::factory()->create(['total_ports' => 10]);

        $response = $this->postJson("/api/v1/geography/boxes/{$box->box_id}/allocate-ports", [
            'count' => 3,
        ]);

        $response->assertStatus(200)
            ->assertJson('status', 'success')
            ->assertJson('data.used_ports', 3)
            ->assertJson('data.available_ports', 7);
    }

    /** @test */
    public function user_can_allocate_more_ports()
    {
        $box = DistributionBox::factory()->create(['total_ports' => 10]);

        // Allocate all 10 ports
        $this->postJson("/api/v1/geography/boxes/{$box->box_id}/allocate-ports", ['count' => 10]);

        // Try to allocate 1 more - should fail
        $response = $this->postJson("/api/v1/geography/boxes/{$box->box_id}/allocate-ports", [
            'count' => 1,
        ]);

        $response->assertStatus(422)
            ->assertJsonContains('message', 'No available ports');
    }

    /** @test */
    public function user_can_release_ports_from_box()
    {
        $box = DistributionBox::factory()->create(['total_ports' => 10]);

        // Allocate 5 ports
        $this->postJson("/api/v1/geography/boxes/{$box->box_id}/allocate-ports", ['count' => 5]);

        // Release 2 ports
        $response = $this->postJson("/api/v1/geography/boxes/{$box->box_id}/release-ports", [
            'count' => 2,
        ]);

        $response->assertStatus(200)
            ->assertJson('status', 'success')
            ->assertJson('data.used_ports', 3)
            ->assertJson('data.available_ports', 7);
    }

    /** ---------------------- Subscriber Move History ---------------------- */

    /** @test */
    public function user_can_list_move_history()
    {
        $subscriber = \App\Models\Subscriber::factory()->create();

        $move = \App\Models\SubscriberMoveHistory::factory()->create([
            'subscriber_id' => $subscriber->subscriber_id,
            'reason' => 'relocation',
        ]);

        $response = $this->getJson("/api/v1/geography/moves?subscriber_id={$subscriber->subscriber_id}");

        $response->assertStatus(200)
            ->assertJson('status', 'success')
            ->assertCount(1, 'data');
    }

    /** @test */
    public function user_can_create_move_history()
    {
        $subscriber = \App\Models\Subscriber::factory()->create();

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
                'meta',
            ])
            ->assertJson('status', 'success');
    }

    /** @test */
    public function user_can_approve_move()
    {
        $subscriber = \App\Models\Subscriber::factory()->create();

        $move = \App\Models\SubscriberMoveHistory::factory()->create([
            'subscriber_id' => $subscriber->subscriber_id,
            'status' => 'pending',
            'reason' => 'relocation',
        ]);

        $response = $this->postJson("/api/v1/geography/moves/{$move->move_id}/approve", [
            'approved_by_user_id' => 1,
        ]);

        $response->assertStatus(200)
            ->assertJson('status', 'success')
            ->assertJson('data.status', 'approved');
    }

    /** @test */
    public function user_can_complete_move()
    {
        $subscriber = \App\Models\Subscriber::factory()->create();

        // Create and approve a move
        $move = \App\Models\SubscriberMoveHistory::factory()->create([
            'subscriber_id' => $subscriber->subscriber_id,
            'status' => 'approved',
            'reason' => 'relocation',
        ]);

        // First approve, then complete
        $response = $this->postJson("/api/v1/geography/moves/{$move->move_id}/complete");

        $response->assertStatus(200)
            ->assertJson('status', 'success')
            ->assertJson('data.status', 'completed');
    }

    /** @test */
    public function user_can_cancel_move()
    {
        $subscriber = \App\Models\Subscriber::factory()->create();

        $move = \App\Models\SubscriberMoveHistory::factory()->create([
            'subscriber_id' => $subscriber->subscriber_id,
            'status' => 'pending',
            'reason' => 'relocation',
        ]);

        $response = $this->postJson("/api/v1/geography/moves/{$move->move_id}/cancel");

        $response->assertStatus(200)
            ->assertJson('status', 'success')
            ->assertJson('data.status', 'cancelled');
    }

    /** ---------------------- Subscriber Relocation ---------------------- */

    /** @test */
    public function user_can_relocate_subscriber()
    {
        // Create a full hierarchy: Zone -> Subzone -> Branch -> Box
        $zone = Zone::factory()->create();
        $subzone = Subzone::factory()->create(['zone_id' => $zone->zone_id]);
        $branch = Branch::factory()->create(['subzone_id' => $subzone->subzone_id]);
        $box = DistributionBox::factory()->create(['branch_id' => $branch->branch_id, 'total_ports' => 5]);

        // Create subscriber in the box
        $subscriber = \App\Models\Subscriber::factory()->create([
            'zone_id' => $zone->zone_id,
            'subzone_id' => $subzone->subzone_id,
            'branch_id' => $branch->branch_id,
            'box_id' => $box->box_id,
            'port_number' => 1,
        ]);

        // Create a move history (approved)
        $move = \App\Models\SubscriberMoveHistory::factory()->create([
            'subscriber_id' => $subscriber->subscriber_id,
            'to_zone_id' => $zone->zone_id,
            'to_subzone_id' => $zone->zone_id,
            'to_branch_id' => $branch->branch_id,
            'to_box_id' => $box->box_id,
            'reason' => 'relocation',
            'status' => 'approved',
        ]);

        $response = $this->postJson("/api/v1/geography/subscribers/{$subscriber->subscriber_id}/relocate", [
            'move_id' => $move->move_id,
        ]);

        $response->assertStatus(200)
            ->assertJson('status', 'relocated')
            ->assertJson('location_path', $subscriber->load(['zone', 'subzone', 'branch', 'distributionBox'])->location_path);
    }

    /** @test */
    public function user_can_get_subscriber_location_path()
    {
        $zone = Zone::factory()->create();
        $subzone = Subzone::factory()->create(['zone_id' => $zone->zone_id]);
        $branch = Branch::factory()->create(['subzone_id' => $subzone->subzone_id]);
        $box = DistributionBox::factory()->create(['branch_id' => $branch->branch_id, 'total_ports' => 5]);

        $subscriber = \App\Models\Subscriber::factory()->create([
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
            ->assertJson('data.location_path', $subscriber->location_path);
    }
}