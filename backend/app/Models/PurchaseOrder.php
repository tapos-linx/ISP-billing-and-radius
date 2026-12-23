<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrder extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'purchase_orders';

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public $timestamps = true;

    protected $fillable = [
        'po_number',
        'vendor_id',
        'tenant_id',
        'reference_number',
        'subtotal_bdt',
        'discount_amount_bdt',
        'vat_amount_bdt',
        'total_bdt',
        'description',
        'status',
        'order_date',
        'expected_delivery_date',
        'received_date',
    ];

    protected $casts = [
        'subtotal_bdt' => 'decimal:2',
        'discount_amount_bdt' => 'decimal:2',
        'vat_amount_bdt' => 'decimal:2',
        'total_bdt' => 'decimal:2',
        'order_date' => 'date',
        'expected_delivery_date' => 'date',
        'received_date' => 'date',
    ];

    /**
     * Get the vendor
     */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }

    /**
     * Get the tenant
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /**
     * Get the status as display string
     */
    public function getStatusDisplayAttribute(): string
    {
        return match ($this->status) {
            'draft' => 'Draft',
            'pending' => 'Pending',
            'approved' => 'Approved',
            'received' => 'Received',
            'cancelled' => 'Cancelled',
            default => ucfirst($this->status),
        };
    }
}
