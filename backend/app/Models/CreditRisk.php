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
 * P2-8: Credit Risk Monitoring Models
 */
class CreditProfile extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'credit_profiles';

    protected $primaryKey = 'profile_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'profile_id',
        'tenant_id',
        'subscriber_id',
        'credit_score',
        'credit_tier',
        'credit_limit_bdt',
        'available_credit_bdt',
        'payment_history_months',
        'on_time_payments',
        'late_payments_30d',
        'late_payments_60d',
        'late_payments_90d',
        'total_billed_bdt',
        'total_paid_bdt',
        'total_outstanding_bdt',
        'last_payment_at',
        'last_calculated_at',
        'risk_factors',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'credit_score' => 'float',
            'credit_limit_bdt' => 'float',
            'available_credit_bdt' => 'float',
            'payment_history_months' => 'integer',
            'on_time_payments' => 'integer',
            'late_payments_30d' => 'integer',
            'late_payments_60d' => 'integer',
            'late_payments_90d' => 'integer',
            'total_billed_bdt' => 'float',
            'total_paid_bdt' => 'float',
            'total_outstanding_bdt' => 'float',
            'last_payment_at' => 'datetime',
            'last_calculated_at' => 'datetime',
            'risk_factors' => 'array',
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

    public function alerts(): HasMany
    {
        return $this->hasMany(CreditRiskAlert::class, 'subscriber_id', 'subscriber_id');
    }

    public function paymentPatterns(): HasMany
    {
        return $this->hasMany(PaymentBehaviorPattern::class, 'subscriber_id', 'subscriber_id');
    }
}

class CreditRiskAlert extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'credit_risk_alerts';

    protected $primaryKey = 'alert_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'alert_id',
        'tenant_id',
        'subscriber_id',
        'alert_type',
        'severity',
        'message',
        'context',
        'acknowledged',
        'acknowledged_by',
        'acknowledged_at',
        'auto_resolved',
        'resolved_at',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'acknowledged' => 'boolean',
            'auto_resolved' => 'boolean',
            'context' => 'array',
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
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

class PaymentBehaviorPattern extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'payment_behavior_patterns';

    protected $primaryKey = 'pattern_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'pattern_id',
        'tenant_id',
        'subscriber_id',
        'pattern_type',
        'value',
        'period_start',
        'period_end',
        'details',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'value' => 'float',
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'details' => 'array',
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

class CollectionStrategy extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'collection_strategies';

    protected $primaryKey = 'strategy_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'strategy_id',
        'tenant_id',
        'name',
        'credit_tier',
        'days_overdue_min',
        'days_overdue_max',
        'actions',
        'is_active',
        'priority',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'days_overdue_min' => 'integer',
            'days_overdue_max' => 'integer',
            'actions' => 'array',
            'is_active' => 'boolean',
            'priority' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }
}
