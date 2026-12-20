<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * P2-7: Fraud Detection Rule Model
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
