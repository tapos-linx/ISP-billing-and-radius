<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * P2-11: Cross-Region Incident Model
 * Incidents that span multiple regions requiring coordinated response.
 */
class CrossRegionIncident extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'cross_region_incidents';

    protected $primaryKey = 'incident_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = true;

    protected $fillable = [
        'incident_id',
        'tenant_id',
        'incident_type',
        'title',
        'description',
        'affected_regions',
        'affected_pops',
        'severity',
        'status',
        'lead_investigator',
        'timeline',
        'root_cause_analysis',
        'remediation_actions',
        'estimated_impact_bdt',
        'started_at',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'affected_regions' => 'array',
            'affected_pops' => 'array',
            'severity' => 'string',
            'status' => 'string',
            'lead_investigator' => 'string',
            'timeline' => 'array',
            'root_cause_analysis' => 'array',
            'remediation_actions' => 'array',
            'estimated_impact_bdt' => 'decimal:2',
            'started_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }
}
