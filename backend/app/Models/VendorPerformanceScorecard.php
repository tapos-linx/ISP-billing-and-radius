<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P2-05: Vendor Performance Scorecard Model
 * Periodic performance scorecards for vendors with KPI scores and trend analysis.
 */
class VendorPerformanceScorecard extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'vendor_performance_scorecards';

    protected $primaryKey = 'scorecard_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'scorecard_id',
        'tenant_id',
        'vendor_id',
        'period',
        'period_start',
        'period_end',
        'overall_score',
        'delivery_score',
        'quality_score',
        'support_score',
        'cost_score',
        'innovation_score',
        'kpi_details',
        'trend_analysis',
        'rating',
        'executive_summary',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'overall_score' => 'decimal:2',
            'delivery_score' => 'decimal:2',
            'quality_score' => 'decimal:2',
            'support_score' => 'decimal:2',
            'cost_score' => 'decimal:2',
            'innovation_score' => 'decimal:2',
            'period_start' => 'date',
            'period_end' => 'date',
            'rating' => 'string',
            'kpi_details' => 'array',
            'trend_analysis' => 'array',
            'executive_summary' => 'string',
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
