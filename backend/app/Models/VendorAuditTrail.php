<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P2-05: Vendor Audit Trail Model
 * Audit log entries for vendor-related actions and compliance events.
 */
class VendorAuditTrail extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'vendor_audit_trails';

    protected $primaryKey = 'audit_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'audit_id',
        'tenant_id',
        'vendor_id',
        'audit_type',
        'title',
        'description',
        'audit_date',
        'auditor',
        'outcome',
        'findings',
        'corrective_actions',
        'follow_up_date',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'audit_date' => 'date',
            'auditor' => 'string',
            'outcome' => 'string',
            'findings' => 'array',
            'corrective_actions' => 'array',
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
