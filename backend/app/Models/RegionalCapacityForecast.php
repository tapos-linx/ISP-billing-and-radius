<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P2-11: Regional Capacity Forecast Model
 * Capacity forecasting for regional resources (OLTs, PoPs, bandwidth).
 */
class RegionalCapacityForecast extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'regional_capacity_forecasts';

    protected $primaryKey = 'forecast_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = true;

    protected $fillable = [
        'forecast_id',
        'tenant_id',
        'region_id',
        'resource_type',
        'resource_id',
        'current_utilization_pct',
        'daily_growth_rate_pct',
        'days_to_exhaustion',
        'projected_utilization_30d',
        'projected_utilization_90d',
        'recommended_action',
        'priority',
        'forecasted_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'region_id' => 'integer',
            'current_utilization_pct' => 'decimal:2',
            'daily_growth_rate_pct' => 'decimal:4',
            'days_to_exhaustion' => 'integer',
            'projected_utilization_30d' => 'decimal:2',
            'projected_utilization_90d' => 'decimal:2',
            'priority' => 'string',
            'forecasted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    /**
     * Get the region for this forecast.
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class, 'region_id');
    }
}
