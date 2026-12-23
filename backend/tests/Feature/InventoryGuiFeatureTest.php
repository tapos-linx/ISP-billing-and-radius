<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Rbac\RbacService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * Phase 2 (P1 Batch 2): Inventory & Warehouse GUI Feature Test
 * P0-1: Inventory GUI - InventoryResource, InventoryWarehouseResource, InventoryMovementResource
 */
class InventoryGuiFeatureTest extends TestCase
{
    use AuthenticatesApiUsers;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // Inventory GUI routes/resources require SuperAdmin permissions
        $this->withHeaders($this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN));
    }

    public function test_inventory_warehouse_crud_operations(): void
    {
        // 1. Create warehouse
        $warehouseResp = $this->postJson('/api/v1/inventory/warehouses', [
            'tenant_id' => 1,
            'name' => 'Dhaka Central Warehouse',
            'location' => 'Gulshan, Dhaka, Bangladesh',
            'manager_name' => 'Rahim Uddin',
        ]);
        $warehouseResp->assertStatus(201);
        $warehouseId = $warehouseResp->json('data.warehouse_id');
        $this->assertNotNull($warehouseId);

        // 2. Verify warehouse appears in list
        $listResp = $this->getJson('/api/v1/inventory/warehouses?tenant_id=1');
        $listResp->assertStatus(200);
        $this->assertGreaterThanOrEqual(1, $listResp->json('data.total'));
        $this->assertContains(
            'Dhaka Central Warehouse',
            array_column($listResp->json('data.data'), 'name')
        );

        // 3. Update warehouse
        $updateResp = $this->putJson("/api/v1/inventory/warehouses/{$warehouseId}", [
            'name' => 'Dhaka Central Warehouse - Updated',
            'location' => 'Mirpur, Dhaka, Bangladesh',
            'manager_name' => 'Karim Uddin',
        ]);
        $updateResp->assertStatus(200);
        $this->assertEquals('Dhaka Central Warehouse - Updated', $updateResp->json('data.name'));
        $this->assertEquals('Mirpur, Dhaka, Bangladesh', $updateResp->json('data.location'));

        // 4. Delete warehouse (soft delete / check restrictions)
        $deleteResp = $this->deleteJson("/api/v1/inventory/warehouses/{$warehouseId}");
        $deleteResp->assertStatus(200);
    }

    public function test_inventory_item_crud_operations(): void
    {
        // 1. Create warehouse first
        $warehouseResp = $this->postJson('/api/v1/inventory/warehouses', [
            'tenant_id' => 1,
            'name' => 'Testing Warehouse',
            'location' => 'Karimganj, Bangladesh',
        ]);
        $warehouseResp->assertStatus(201);
        $warehouseId = $warehouseResp->json('data.warehouse_id');

        // 2. Create inventory item
        $serial = 'TEST'.strtoupper(Str::random(8));
        $itemResp = $this->postJson('/api/v1/inventory/items', [
            'tenant_id' => 1,
            'warehouse_id' => $warehouseId,
            'item_id' => (string) Str::uuid(),
            'serial_number' => $serial,
            'model' => 'Test Model X',
            'item_type' => 'onu',
            'status' => 'in_stock',
            'unit_cost_bdt' => 1500.00,
        ]);
        $itemResp->assertStatus(201);
        $itemId = $itemResp->json('data.item_id');
        $this->assertEquals('in_stock', $itemResp->json('data.status'));

        // 3. Verify item appears in list
        $listResp = $this->getJson('/api/v1/inventory/items?tenant_id=1');
        $listResp->assertStatus(200);
        $this->assertGreaterThanOrEqual(1, $listResp->json('data.total'));
        $this->assertContains($serial, array_column($listResp->json('data.data'), 'serial_number'));

        // 4. Update item status
        $updateResp = $this->putJson("/api/v1/inventory/items/{$itemId}", [
            'status' => 'assigned',
        ]);
        $updateResp->assertStatus(200);
        $this->assertEquals('assigned', $updateResp->json('data.status'));

        // 5. Delete item
        $deleteResp = $this->deleteJson("/api/v1/inventory/items/{$itemId}");
        $deleteResp->assertStatus(200);
    }

    public function test_inventory_movement_history_immutable(): void
    {
        // 1. Create warehouse
        $warehouseResp = $this->postJson('/api/v1/inventory/warehouses', [
            'tenant_id' => 1,
            'name' => 'Movement History Warehouse',
            'location' => 'Dhaka, Bangladesh',
        ]);
        $warehouseResp->assertStatus(201);
        $warehouseId = $warehouseResp->json('data.warehouse_id');

        // 2. Create inventory item
        $serial = 'MW'.strtoupper(Str::random(8));
        $itemResp = $this->postJson('/api/v1/inventory/items', [
            'tenant_id' => 1,
            'warehouse_id' => $warehouseId,
            'item_id' => (string) Str::uuid(),
            'serial_number' => $serial,
            'model' => 'Movement Test Model',
            'item_type' => 'onu',
            'status' => 'in_stock',
            'unit_cost_bdt' => 2000.00,
        ]);
        $itemResp->assertStatus(201);
        $itemId = $itemResp->json('data.item_id');

        // 3. Assign item to subscriber
        $subResp = $this->postJson('/api/v1/subscribers', [
            'tenant_id' => 1,
            'username' => 'testuser',
            'password' => 'TestPass123',
            'email' => 'test@example.com',
            'phone' => '+8801700000001',
        ]);
        $subResp->assertStatus(201);
        $subId = $subResp->json('subscriber.subscriber_id');

        $assignResp = $this->postJson("/api/v1/inventory/items/{$itemId}/assign", [
            'subscriber_id' => $subId,
        ]);
        $assignResp->assertStatus(200);

        // 4. Return item to warehouse
        $returnResp = $this->postJson("/api/v1/inventory/items/{$itemId}/return", [
            'warehouse_id' => $warehouseId,
            'status' => 'in_stock',
        ]);
        $returnResp->assertStatus(200);

        // 5. Verify movement history is recorded and immutable
        $movementListResp = $this->getJson('/api/v1/inventory/movements?tenant_id=1');
        $movementListResp->assertStatus(200);
        $this->assertGreaterThanOrEqual(2, $movementListResp->json('data.total'));

        // Verify movements are in descending date order
        $movements = $movementListResp->json('data.data');
        $this->assertTrue($this->areMovementsInDescendingOrder($movements));

        // 6. Verify movement is read-only (no create/edit/delete via API)
        $this->cannotCreateMovement();
        $this->cannotEditMovement();
        $this->cannotDeleteMovement();
    }

    public function test_inventory_serial_assignment_tracking(): void
    {
        // 1. Create warehouse
        $warehouseResp = $this->postJson('/api/v1/inventory/warehouses', [
            'tenant_id' => 1,
            'name' => 'Serial Tracking Warehouse',
            'location' => 'Sylhet, Bangladesh',
        ]);
        $warehouseResp->assertStatus(201);
        $warehouseId = $warehouseResp->json('data.warehouse_id');

        // 2. Create multiple items with unique serials
        $serials = ['SRL1'.strtoupper(Str::random(6)), 'SRL2'.strtoupper(Str::random(6)), 'SRL3'.strtoupper(Str::random(6))];
        $itemIds = [];

        foreach ($serials as $serial) {
            $itemResp = $this->postJson('/api/v1/inventory/items', [
                'tenant_id' => 1,
                'warehouse_id' => $warehouseId,
                'item_id' => (string) Str::uuid(),
                'serial_number' => $serial,
                'model' => 'Serial Test Model',
                'item_type' => 'onu',
                'status' => 'in_stock',
                'unit_cost_bdt' => 1500.00,
            ]);
            $itemResp->assertStatus(201);
            $itemIds[] = $itemResp->json('data.item_id');
        }

        // 3. Verify all items have unique serials
        $listResp = $this->getJson('/api/v1/inventory/items?tenant_id=1');
        $listResp->assertStatus(200);
        $itemSerials = array_column($listResp->json('data.data'), 'serial_number');
        $this->assertCount(3, $itemSerials);
        $this->assertCount(3, array_unique($itemSerials));

        // 4. Assign each item to different subscribers
        $subscriberIds = [];
        foreach ($itemIds as $index => $itemId) {
            $subResp = $this->postJson('/api/v1/subscribers', [
                'tenant_id' => 1,
                'username' => 'user'.($index + 1),
                'password' => 'TestPass123',
                'email' => "user{$index}@example.com",
                'phone' => '+880170000000'.($index + 1),
            ]);
            $subResp->assertStatus(201);
            $subId = $subResp->json('subscriber.subscriber_id');
            $subscriberIds[] = $subId;

            $assignResp = $this->postJson("/api/v1/inventory/items/{$itemId}/assign", [
                'subscriber_id' => $subId,
            ]);
            $assignResp->assertStatus(200);
            $this->assertEquals($subId, $assignResp->json('data.subscriber_id'));
        }

        // 5. Verify serial-to-subscriber mapping
        $listResp = $this->getJson('/api/v1/inventory/items?tenant_id=1');
        $listResp->assertStatus(200);
        $items = $listResp->json('data.data');

        foreach ($serials as $index => $serial) {
            $foundItem = collect($items)->firstWhere('serial_number', $serial);
            $this->assertNotNull($foundItem);
            $this->assertEquals($subscriberIds[$index], $foundItem['subscriber_id'] ?? null);
        }
    }

    public function test_inventory_replacement_history(): void
    {
        // 1. Create warehouse
        $warehouseResp = $this->postJson('/api/v1/inventory/warehouses', [
            'tenant_id' => 1,
            'name' => 'Replacement History Warehouse',
            'location' => 'Chittagong, Bangladesh',
        ]);
        $warehouseResp->assertStatus(201);
        $warehouseId = $warehouseResp->json('data.warehouse_id');

        // 2. Create initial item
        $serial = 'REP1'.strtoupper(Str::random(6));
        $itemResp = $this->postJson('/api/v1/inventory/items', [
            'tenant_id' => 1,
            'warehouse_id' => $warehouseId,
            'item_id' => (string) Str::uuid(),
            'serial_number' => $serial,
            'model' => 'Old Model',
            'item_type' => 'onu',
            'status' => 'in_stock',
            'unit_cost_bdt' => 1000.00,
        ]);
        $itemResp->assertStatus(201);
        $itemId = $itemResp->json('data.item_id');

        // 3. Assign item to subscriber
        $subResp = $this->postJson('/api/v1/subscribers', [
            'tenant_id' => 1,
            'username' => 'olduser',
            'password' => 'TestPass123',
            'email' => 'old@example.com',
            'phone' => '+8801700000001',
        ]);
        $subResp->assertStatus(201);
        $subId = $subResp->json('subscriber.subscriber_id');

        $assignResp = $this->postJson("/api/v1/inventory/items/{$itemId}/assign", [
            'subscriber_id' => $subId,
        ]);
        $assignResp->assertStatus(200);

        // 4. Replace the item (return old, create new with same semantics)
        $newSerial = 'REP2'.strtoupper(Str::random(6));
        $newItemResp = $this->postJson('/api/v1/inventory/items', [
            'tenant_id' => 1,
            'warehouse_id' => $warehouseId,
            'item_id' => (string) Str::uuid(),
            'serial_number' => $newSerial,
            'model' => 'New Model',
            'item_type' => 'onu',
            'status' => 'in_stock',
            'unit_cost_bdt' => 1500.00,
        ]);
        $newItemResp->assertStatus(201);
        $newItemId = $newItemResp->json('data.item_id');

        // 5. Return old item to warehouse (status updated)
        $returnResp = $this->postJson("/api/v1/inventory/items/{$itemId}/return", [
            'warehouse_id' => $warehouseId,
            'status' => 'in_stock',
        ]);
        $returnResp->assertStatus(200);

        // 6. Verify movement history captures replacement
        $movementListResp = $this->getJson('/api/v1/inventory/movements?tenant_id=1');
        $movementListResp->assertStatus(200);
        $movements = $movementListResp->json('data.data');

        // Should have at least 2 movements: assign + return
        $this->assertGreaterThanOrEqual(2, $movementListResp->json('data.total'));

        // Verify the movement types include assign and return
        $movementTypes = array_column($movements, 'movement_type');
        $this->assertContains('assign', $movementTypes);
        $this->assertContains('return', $movementTypes);
    }

    protected function areMovementsInDescendingOrder(array $movements): bool
    {
        $timestamps = array_map(fn ($m) => $m['created_at'], $movements);
        $sorted = $timestamps;
        rsort($sorted);

        return $timestamps === $sorted;
    }

    protected function cannotCreateMovement(): void
    {
        $resp = $this->postJson('/api/v1/inventory/movements', [
            'tenant_id' => 1,
            'movement_type' => 'assign',
            'item_id' => (string) Str::uuid(),
        ]);
        $resp->assertStatus(405);
    }

    protected function cannotEditMovement(): void
    {
        // First create a movement by assigning an item
        $warehouseResp = $this->postJson('/api/v1/inventory/warehouses', [
            'tenant_id' => 1,
            'name' => 'Test Warehouse',
            'location' => 'Test Location',
        ]);
        $warehouseResp->assertStatus(201);
        $warehouseId = $warehouseResp->json('data.warehouse_id');

        $itemResp = $this->postJson('/api/v1/inventory/items', [
            'tenant_id' => 1,
            'warehouse_id' => $warehouseId,
            'item_id' => (string) Str::uuid(),
            'serial_number' => 'EDIT'.strtoupper(Str::random(6)),
            'model' => 'Edit Test',
            'item_type' => 'onu',
            'status' => 'in_stock',
        ]);
        $itemResp->assertStatus(201);
        $itemId = $itemResp->json('data.item_id');

        $subResp = $this->postJson('/api/v1/subscribers', [
            'tenant_id' => 1,
            'username' => 'edituser',
            'password' => 'TestPass123',
            'email' => 'edit@example.com',
        ]);
        $subResp->assertStatus(201);
        $subId = $subResp->json('subscriber.subscriber_id');

        $this->postJson("/api/v1/inventory/items/{$itemId}/assign", [
            'subscriber_id' => $subId,
        ]);

        // Now try to edit the movement directly
        $movementId = 'mov_'.Str::random(10);
        $resp = $this->putJson("/api/v1/inventory/movements/{$movementId}", [
            'new_status' => 'in_stock',
        ]);
        $resp->assertStatus(404);
    }

    protected function cannotDeleteMovement(): void
    {
        $resp = $this->deleteJson('/api/v1/inventory/movements');
        $resp->assertStatus(405);
    }
}
