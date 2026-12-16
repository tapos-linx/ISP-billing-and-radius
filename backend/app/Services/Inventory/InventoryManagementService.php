<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryWarehouse;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * P1-14: Carrier Serialized Inventory & Warehouse Asset Tracking Service
 * Tracks ONUs, optical transceivers, routers, and drop cables by unique serial/FSAN/MAC
 * across central/zonal depots, field vans, and customer premises.
 */
class InventoryManagementService
{
    /**
     * Create or retrieve an inventory warehouse depot
     */
    public function createWarehouse(int $tenantId, string $name, string $location, ?string $managerName = null): InventoryWarehouse
    {
        /** @var InventoryWarehouse $warehouse */
        $warehouse = InventoryWarehouse::withoutGlobalScopes()->create([
            'warehouse_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'name' => $name,
            'location' => $location,
            'manager_name' => $managerName,
            'created_at' => Carbon::now(),
        ]);

        return $warehouse;
    }

    /**
     * Ingest/receive serialized hardware into a target warehouse
     *
     * @param  array<string, mixed>  $data
     */
    public function receiveItem(int $tenantId, array $data): InventoryItem
    {
        $itemId = (string) ($data['item_id'] ?? Str::uuid());
        $warehouseId = (string) $data['warehouse_id'];

        /** @var InventoryItem $item */
        $item = InventoryItem::withoutGlobalScopes()->create([
            'item_id' => $itemId,
            'tenant_id' => $tenantId,
            'warehouse_id' => $warehouseId,
            'serial_number' => (string) $data['serial_number'],
            'model' => (string) $data['model'],
            'item_type' => (string) ($data['item_type'] ?? 'onu'),
            'status' => 'in_stock',
            'unit_cost_bdt' => isset($data['unit_cost_bdt']) ? (float) $data['unit_cost_bdt'] : 0.0,
            'created_at' => Carbon::now(),
        ]);

        // Record movement for receive
        $this->recordMovement([
            'tenant_id' => $tenantId,
            'item_id' => $itemId,
            'warehouse_id_to' => $warehouseId,
            'movement_type' => 'receive',
            'serial_number' => $item->serial_number,
            'previous_status' => null,
            'new_status' => 'in_stock',
            'quantity' => 1,
            'notes' => 'Item received into warehouse',
        ]);

        return $item;
    }

    /**
     * Transfer an inventory item to another warehouse depot
     */
    public function transferWarehouse(string $itemId, string $destinationWarehouseId): ?InventoryItem
    {
        /** @var InventoryItem|null $item */
        $item = InventoryItem::withoutGlobalScopes()->find($itemId);
        if ($item !== null) {
            $item->warehouse_id = $destinationWarehouseId;
            $item->save();
        }

        return $item;
    }

    /**
     * Assign a CPE device (ONU, Router) to a subscriber upon installation
     */
    public function assignToSubscriber(string $itemId, string $subscriberId): ?InventoryItem
    {
        /** @var InventoryItem|null $item */
        $item = InventoryItem::withoutGlobalScopes()->find($itemId);
        if ($item !== null) {
            $previousStatus = $item->status;
            $item->subscriber_id = $subscriberId;
            $item->status = 'assigned';
            $item->save();

            // Record movement for assignment
            $this->recordMovement([
                'tenant_id' => $item->tenant_id,
                'item_id' => $itemId,
                'warehouse_id_from' => $item->warehouse_id,
                'subscriber_id' => $subscriberId,
                'movement_type' => 'assign',
                'serial_number' => $item->serial_number,
                'previous_status' => $previousStatus,
                'new_status' => 'assigned',
                'quantity' => 1,
                'notes' => "Item assigned to subscriber {$subscriberId}",
            ]);
        }

        return $item;
    }

    /**
     * Return an item from a subscriber back to warehouse (e.g. upon service termination or hardware upgrade)
     */
    public function returnToWarehouse(string $itemId, string $warehouseId, string $status = 'in_stock'): ?InventoryItem
    {
        /** @var InventoryItem|null $item */
        $item = InventoryItem::withoutGlobalScopes()->find($itemId);
        if ($item !== null) {
            $previousStatus = $item->status;
            $fromWarehouseId = $item->warehouse_id;
            $subscriberId = $item->subscriber_id;
            $item->subscriber_id = null;
            $item->warehouse_id = $warehouseId;
            $item->status = $status;
            $item->save();

            // Record movement for return
            $this->recordMovement([
                'tenant_id' => $item->tenant_id,
                'item_id' => $itemId,
                'warehouse_id_from' => $fromWarehouseId,
                'warehouse_id_to' => $warehouseId,
                'subscriber_id' => $subscriberId,
                'movement_type' => 'return',
                'serial_number' => $item->serial_number,
                'previous_status' => $previousStatus,
                'new_status' => $status,
                'quantity' => 1,
                'notes' => "Item returned to warehouse {$warehouseId} with status {$status}",
            ]);
        }

        return $item;
    }

    /**
     * Record an inventory movement for audit trail
     *
     * @param  array<string, mixed>  $data
     */
    protected function recordMovement(array $data): void
    {
        InventoryMovement::withoutGlobalScopes()->create([
            'movement_id' => (string) Str::uuid(),
            'tenant_id' => $data['tenant_id'],
            'item_id' => $data['item_id'],
            'warehouse_id_from' => $data['warehouse_id_from'] ?? null,
            'warehouse_id_to' => $data['warehouse_id_to'] ?? null,
            'subscriber_id' => $data['subscriber_id'] ?? null,
            'movement_type' => $data['movement_type'],
            'serial_number' => $data['serial_number'],
            'previous_status' => $data['previous_status'],
            'new_status' => $data['new_status'],
            'quantity' => $data['quantity'] ?? 1,
            'notes' => $data['notes'] ?? null,
            'created_at' => Carbon::now(),
        ]);
    }

    /**
     * Get stock inventory summary for a warehouse
     *
     * @return array<string, mixed>
     */
    public function getWarehouseStockSummary(string $warehouseId): array
    {
        /** @var Collection<int, InventoryItem> $items */
        $items = InventoryItem::withoutGlobalScopes()
            ->where('warehouse_id', $warehouseId)
            ->get();

        $byType = [];
        $byStatus = [];

        foreach ($items as $item) {
            $type = (string) $item->item_type;
            $status = (string) $item->status;

            $byType[$type] = ($byType[$type] ?? 0) + 1;
            $byStatus[$status] = ($byStatus[$status] ?? 0) + 1;
        }

        return [
            'warehouse_id' => $warehouseId,
            'total_items' => $items->count(),
            'by_type' => $byType,
            'by_status' => $byStatus,
        ];
    }
}
