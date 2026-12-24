<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * P2-10: Financial Anomaly Rule Model
 * Rules that define what constitutes a financial anomaly for detection.
 */
class FinancialAnomalyRule extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'financial_anomaly_rules';

    protected $primaryKey = 'rule_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'rule_id',
        'tenant_id',
        'name',
        'category',
        'description',
        'detection_config',
        'threshold_value',
        'threshold_operator',
        'lookback_days',
        'severity',
        'is_active',
        'notification_channels',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'threshold_value' => 'decimal:4',
            'lookback_days' => 'integer',
            'severity' => 'string',
            'is_active' => 'boolean',
            'detection_config' => 'array',
            'threshold_operator' => 'string',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }
}
