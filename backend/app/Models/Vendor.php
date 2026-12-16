<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Vendor extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'vendors';

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public $timestamps = true;

    protected $fillable = [
        'vendor_code',
        'vendor_name',
        'contact_person',
        'email',
        'phone',
        'address',
        'tax_id',
        'currency',
        'is_active',
        'tenant_id',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'tenant_id' => 'integer',
            'currency' => 'string',
        ];
    }

    /**
     * Normalize scope to active only
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Find active vendor by code
     */
    public static function findByCode(string $vendorCode, int $tenantId = 1): ?self
    {
        return static::query()
            ->active()
            ->where('vendor_code', $vendorCode)
            ->where('tenant_id', $tenantId)
            ->first();
    }

    /**
     * Get purchase orders for this vendor
     */
    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class, 'vendor_id');
    }

    /**
     * Get supplier invoices for this vendor
     */
    public function supplierInvoices(): HasMany
    {
        return $this->hasMany(SupplierInvoice::class, 'vendor_id');
    }
}
