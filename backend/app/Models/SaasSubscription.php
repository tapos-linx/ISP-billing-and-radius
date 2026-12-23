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
 * P2-5: SaaS Subscription Management Models
 */
class SaasPlan extends Model
{
    use HasFactory;

    protected $table = 'saas_plans';

    protected $primaryKey = 'plan_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'plan_id',
        'name',
        'slug',
        'description',
        'monthly_price_bdt',
        'annual_price_bdt',
        'features',
        'limits',
        'billing_cycle',
        'is_active',
        'is_public',
        'sort_order',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'monthly_price_bdt' => 'float',
            'annual_price_bdt' => 'float',
            'features' => 'array',
            'limits' => 'array',
            'is_active' => 'boolean',
            'is_public' => 'boolean',
            'sort_order' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(SaasSubscription::class, 'plan_id', 'plan_id');
    }
}

class SaasSubscription extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'saas_subscriptions';

    protected $primaryKey = 'subscription_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'subscription_id',
        'tenant_id',
        'plan_id',
        'subscriber_id',
        'status',
        'current_price_bdt',
        'billing_cycle',
        'current_period_start',
        'current_period_end',
        'trial_ends_at',
        'cancelled_at',
        'cancel_reason',
        'metadata',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'current_price_bdt' => 'float',
            'current_period_start' => 'datetime',
            'current_period_end' => 'datetime',
            'trial_ends_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'metadata' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SaasPlan::class, 'plan_id', 'plan_id');
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id', 'subscriber_id');
    }

    public function usageRecords(): HasMany
    {
        return $this->hasMany(SaasUsageRecord::class, 'subscription_id', 'subscription_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(SaasInvoice::class, 'subscription_id', 'subscription_id');
    }
}

class SaasUsageRecord extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'saas_usage_records';

    protected $primaryKey = 'usage_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'usage_id',
        'tenant_id',
        'subscription_id',
        'metric_name',
        'quantity',
        'unit',
        'recorded_at',
        'metadata',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'quantity' => 'float',
            'recorded_at' => 'datetime',
            'metadata' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(SaasSubscription::class, 'subscription_id', 'subscription_id');
    }
}

class SaasInvoice extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'saas_invoices';

    protected $primaryKey = 'invoice_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'invoice_id',
        'tenant_id',
        'subscription_id',
        'subtotal_bdt',
        'tax_bdt',
        'total_bdt',
        'currency',
        'status',
        'issued_at',
        'due_at',
        'paid_at',
        'line_items',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'subtotal_bdt' => 'float',
            'tax_bdt' => 'float',
            'total_bdt' => 'float',
            'issued_at' => 'datetime',
            'due_at' => 'datetime',
            'paid_at' => 'datetime',
            'line_items' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(SaasSubscription::class, 'subscription_id', 'subscription_id');
    }
}
