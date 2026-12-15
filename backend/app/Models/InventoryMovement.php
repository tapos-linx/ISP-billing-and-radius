<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P0-1: Inventory Movement History Model
 * Immutable audit trail of all item movements: receives, assignments, returns, transfers, replacements.
 * Movement records are never deleted (soft delete disabled) to preserve audit integrity.
 */
class InventoryMovement extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'inventory_movements';

    protected $primaryKey = 'movement_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'movement_id',
        'tenant_id',
        'item_id',
        'warehouse_id_from',
        'warehouse_id_to',
        'subscriber_id',
        'movement_type',
        'serial_number',
        'previous_status',
        'new_status',
        'quantity',
        'notes',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'quantity' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'item_id', 'item_id');
    }

    public function warehouseFrom(): BelongsTo
    {
        return $this->belongsTo(InventoryWarehouse::class, 'warehouse_id_from', 'warehouse_id');
    }

    public function warehouseTo(): BelongsTo
    {
        return $this->belongsTo(InventoryWarehouse::class, 'warehouse_id_to', 'warehouse_id');
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo('App\Models\Subscriber::class', 'subscriber_id', 'subscriber_id');
    }
}
