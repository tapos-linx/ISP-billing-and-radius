<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * P2-10: Revenue Leakage Tracker Model
 * Track identified revenue leakage incidents with evidence and remediation plans.
 */
class RevenueLeakageTracker extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'revenue_leakage_trackers';

    protected $primaryKey = 'tracker_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'tracker_id',
        'tenant_id',
        'leakage_category',
        'description',
        'estimated_monthly_loss_bdt',
        'confirmed_loss_bdt',
        'status',
        'evidence',
        'remediation_plan',
        'detected_at',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'estimated_monthly_loss_bdt' => 'decimal:2',
            'confirmed_loss_bdt' => 'decimal:2',
            'status' => 'string',
            'evidence' => 'array',
            'remediation_plan' => 'array',
            'detected_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }
}
