<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P2-7: Fraud Detection Case Model
 *
 * @property Carbon|null $resolved_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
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
