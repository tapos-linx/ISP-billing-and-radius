<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * P2-2: Fault Correlation & Root Cause Analysis Model
 */
class FaultCorrelation extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'fault_correlations';

    protected $primaryKey = 'correlation_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'correlation_id',
        'tenant_id',
        'correlation_type',
        'source_alarm_ids',
        'root_cause_alarm_id',
        'confidence_score',
        'status',
        'ai_analysis',
        'affected_resources',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'source_alarm_ids' => 'array',
            'root_cause_alarm_id' => 'string',
            'confidence_score' => 'float',
            'affected_resources' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }
}

class FaultCorrelationRule extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'fault_correlation_rules';

    protected $primaryKey = 'rule_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'rule_id',
        'tenant_id',
        'name',
        'alarm_type_pattern',
        'time_window_minutes',
        'min_occurrences',
        'correlation_type',
        'confidence_threshold',
        'is_active',
        'action_template',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'time_window_minutes' => 'integer',
            'min_occurrences' => 'integer',
            'confidence_threshold' => 'float',
            'is_active' => 'boolean',
            'action_template' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }
}
