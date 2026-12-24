<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P2-05: Vendor Compliance Assessment Model
 * compliance assessments against standards (ISO, telco regulations, etc.).
 */
class VendorComplianceAssessment extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'vendor_compliance_assessments';

    protected $primaryKey = 'assessment_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'assessment_id',
        'tenant_id',
        'vendor_id',
        'assessment_type',
        'standard',
        'overall_score',
        'rating',
        'criteria_scores',
        'findings',
        'recommendations',
        'assessed_date',
        'next_assessment_due',
        'assessor',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'overall_score' => 'decimal:2',
            'assessed_date' => 'date',
            'next_assessment_due' => 'date',
            'status' => 'string',
            'criteria_scores' => 'array',
            'findings' => 'array',
            'recommendations' => 'array',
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
