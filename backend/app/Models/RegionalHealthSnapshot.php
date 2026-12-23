<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P2-11: Regional Health Snapshot Model
 * Captured health metrics for a region at a point in time.
 */
class RegionalHealthSnapshot extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'regional_health_snapshots';

    protected $primaryKey = 'snapshot_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = true;

    protected $fillable = [
        'snapshot_id',
        'tenant_id',
        'region_id',
        'total_subscribers',
        'active_subscribers',
        'offline_subscribers',
        'overall_availability_pct',
        'avg_latency_ms',
        'avg_packet_loss_pct',
        'active_alarms',
        'critical_alarms',
        'bandwidth_utilization_pct',
        'mrr_bdt',
        'new_connections_today',
        'churn_today',
        'pop_metrics',
        'olt_metrics',
        'radius_metrics',
        'captured_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'region_id' => 'integer',
            'total_subscribers' => 'integer',
            'active_subscribers' => 'integer',
            'offline_subscribers' => 'integer',
            'overall_availability_pct' => 'decimal:2',
            'avg_latency_ms' => 'decimal:2',
            'avg_packet_loss_pct' => 'decimal:4',
            'active_alarms' => 'integer',
            'critical_alarms' => 'integer',
            'bandwidth_utilization_pct' => 'decimal:2',
            'mrr_bdt' => 'decimal:2',
            'new_connections_today' => 'integer',
            'churn_today' => 'integer',
            'pop_metrics' => 'array',
            'olt_metrics' => 'array',
            'radius_metrics' => 'array',
            'captured_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    /**
     * Get the region for this snapshot.
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class, 'region_id');
    }
}
