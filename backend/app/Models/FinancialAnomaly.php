<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P2-10: Financial Anomaly Model
 * Detected financial anomalies with deviation analysis and impact tracking.
 */
class FinancialAnomaly extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'financial_anomalies';

    protected $primaryKey = 'anomaly_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'anomaly_id',
        'tenant_id',
        'rule_id',
        'entity_type',
        'entity_id',
        'anomaly_type',
        'expected_value',
        'actual_value',
        'deviation_pct',
        'financial_impact_bdt',
        'severity',
        'status',
        'context',
        'investigator_notes',
        'assigned_to',
        'resolved_at',
        'resolution',
        'detected_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'rule_id' => 'string',
            'entity_id' => 'string',
            'expected_value' => 'decimal:4',
            'actual_value' => 'decimal:4',
            'deviation_pct' => 'decimal:4',
            'financial_impact_bdt' => 'decimal:2',
            'severity' => 'string',
            'status' => 'string',
            'context' => 'array',
            'detected_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    /**
     * Get the defining rule for this anomaly.
     */
    public function rule(): ?BelongsTo
    {
        return $this->belongsTo(FinancialAnomalyRule::class, 'rule_id', 'rule_id');
    }
}
