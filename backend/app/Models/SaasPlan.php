<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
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
