<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * P2-7: Fraud Detection Models
 */
class FraudRule extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'fraud_rules';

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
        'conditions',
        'severity',
        'risk_score_weight',
        'is_active',
        'auto_block',
        'actions',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'conditions' => 'array',
            'severity' => 'integer',
            'risk_score_weight' => 'float',
            'is_active' => 'boolean',
            'auto_block' => 'boolean',
            'actions' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function cases(): HasMany
    {
        return $this->hasMany(FraudCase::class, 'rule_id', 'rule_id');
    }
}

class FraudCase extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'fraud_cases';

    protected $primaryKey = 'case_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'case_id',
        'tenant_id',
        'subscriber_id',
        'rule_id',
        'case_type',
        'risk_score',
        'status',
        'evidence',
        'triggered_rules',
        'investigator_notes',
        'assigned_to',
        'resolved_at',
        'resolution',
        'financial_impact_bdt',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'risk_score' => 'float',
            'evidence' => 'array',
            'triggered_rules' => 'array',
            'financial_impact_bdt' => 'float',
            'resolved_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(FraudRule::class, 'rule_id', 'rule_id');
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id', 'subscriber_id');
    }
}

class FraudRiskScore extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'fraud_risk_scores';

    protected $primaryKey = 'score_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'score_id',
        'tenant_id',
        'subscriber_id',
        'overall_score',
        'component_scores',
        'top_factors',
        'risk_level',
        'calculated_at',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'overall_score' => 'float',
            'component_scores' => 'array',
            'top_factors' => 'array',
            'calculated_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id', 'subscriber_id');
    }
}

class VelocityCheck extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'velocity_checks';

    protected $primaryKey = 'check_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'check_id',
        'tenant_id',
        'subscriber_id',
        'check_type',
        'count',
        'time_window_minutes',
        'threshold',
        'exceeded',
        'window_start',
        'window_end',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'count' => 'integer',
            'time_window_minutes' => 'integer',
            'threshold' => 'float',
            'exceeded' => 'boolean',
            'window_start' => 'datetime',
            'window_end' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id', 'subscriber_id');
    }
}
