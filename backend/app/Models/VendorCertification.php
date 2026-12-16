<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P2-05: Vendor Certification Management Model
 * Certifications held by vendors (e.g., ISO, carrier-specific, equipment manufacturer).
 */
class VendorCertification extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'vendor_certifications';

    protected $primaryKey = 'certification_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'certification_id',
        'tenant_id',
        'vendor_id',
        'certification_name',
        'certification_body',
        'certification_number',
        'scope',
        'issued_date',
        'expiry_date',
        'status',
        'certified_products',
        'certified_regions',
        'document_references',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'certification_number' => 'string',
            'issued_date' => 'date',
            'expiry_date' => 'date',
            'status' => 'string',
            'certified_products' => 'array',
            'certified_regions' => 'array',
            'document_references' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    /**
     * Get the owning vendor.
     */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }
}
