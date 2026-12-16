<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P2-11: Regional Alert Model
 * Alerts triggered for a specific region based on health thresholds.
 */
class RegionalAlert extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'regional_alerts';

    protected $primaryKey = 'alert_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = true;

    protected $fillable = [
        'alert_id',
        'tenant_id',
        'region_id',
        'alert_type',
        'severity',
        'title',
        'description',
        'affected_resources',
        'threshold_breached',
        'acknowledged',
        'acknowledged_by',
        'acknowledged_at',
        'auto_resolved',
        'resolved_at',
        'triggered_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'region_id' => 'integer',
            'severity' => 'string',
            'affected_resources' => 'array',
            'threshold_breached' => 'array',
            'acknowledged' => 'boolean',
            'acknowledged_by' => 'string',
            'acknowledged_at' => 'datetime',
            'auto_resolved' => 'boolean',
            'resolved_at' => 'datetime',
            'triggered_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    /**
     * Get the region for this alert.
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class, 'region_id');
    }
}
