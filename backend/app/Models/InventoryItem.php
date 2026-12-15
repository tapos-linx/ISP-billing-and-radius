<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * P1-14: Serialized Inventory Item Model
 */
class InventoryItem extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'inventory_items';

    protected $primaryKey = 'item_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'item_id',
        'tenant_id',
        'warehouse_id',
        'subscriber_id',
        'serial_number',
        'model',
        'item_type',
        'status',
        'unit_cost_bdt',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'unit_cost_bdt' => 'float',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(InventoryWarehouse::class, 'warehouse_id', 'warehouse_id');
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id', 'subscriber_id');
    }

    /**
     * Assign this inventory item to a subscriber and record an 'assign' movement.
     */
    public function assignToSubscriber(string $subscriberId): ?InventoryItem
    {
        $previousStatus = $this->status;
        $fromWarehouseId = $this->warehouse_id;

        $this->subscriber_id = $subscriberId;
        $this->status = 'assigned';
        $this->save();

        $this->recordMovement([
            'tenant_id' => $this->tenant_id,
            'item_id' => $this->item_id,
            'warehouse_id_from' => $fromWarehouseId,
            'subscriber_id' => $subscriberId,
            'movement_type' => 'assign',
            'serial_number' => $this->serial_number,
            'previous_status' => $previousStatus,
            'new_status' => 'assigned',
            'quantity' => 1,
            'notes' => "Item assigned to subscriber {$subscriberId}",
        ]);

        return $this;
    }

    /**
     * Return this inventory item from a subscriber back to a warehouse and record a 'return' movement.
     */
    public function returnToWarehouse(string $warehouseId, string $status = 'in_stock'): ?InventoryItem
    {
        $previousStatus = $this->status;
        $fromWarehouseId = $this->warehouse_id;
        $subscriberId = $this->subscriber_id;

        $this->subscriber_id = null;
        $this->warehouse_id = $warehouseId;
        $this->status = $status;
        $this->save();

        $this->recordMovement([
            'tenant_id' => $this->tenant_id,
            'item_id' => $this->item_id,
            'warehouse_id_from' => $fromWarehouseId,
            'warehouse_id_to' => $warehouseId,
            'subscriber_id' => $subscriberId,
            'movement_type' => 'return',
            'serial_number' => $this->serial_number,
            'previous_status' => $previousStatus,
            'new_status' => $status,
            'quantity' => 1,
            'notes' => "Item returned to warehouse {$warehouseId} with status {$status}",
        ]);

        return $this;
    }

    /**
     * Record an inventory movement for audit trail.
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
}
