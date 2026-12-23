<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * P2-10: Billing Reconciliation Gap Model
 * Discrepancies between source and target systems in billing data.
 */
class BillingReconciliationGap extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'billing_reconciliation_gaps';

    protected $primaryKey = 'gap_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'gap_id',
        'tenant_id',
        'source_system',
        'target_system',
        'reconciliation_type',
        'source_total_bdt',
        'target_total_bdt',
        'variance_bdt',
        'variance_pct',
        'source_count',
        'target_count',
        'count_variance',
        'status',
        'sample_discrepancies',
        'period_start',
        'period_end',
        'detected_at',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'source_total_bdt' => 'decimal',
            'target_total_bdt' => 'decimal',
            'variance_bdt' => 'decimal',
            'variance_pct' => 'decimal',
            'source_count' => 'integer',
            'target_count' => 'integer',
            'count_variance' => 'integer',
            'status' => 'string',
            'sample_discrepancies' => 'array',
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'detected_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }
}
