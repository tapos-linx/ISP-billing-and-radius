<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * P1-4 / P0-10: Bank Statement Model
 *
 * Reconciliation statuses:
 *  - uploaded: statement imported, lines pending reconciliation
 *  - partially_reconciled: some lines matched, some pending/unmatched
 *  - fully_reconciled: all lines matched
 */
class BankStatement extends Model
{
    const STATUS_UPLOADED = 'uploaded';

    const STATUS_PARTIALLY_RECONCILED = 'partially_reconciled';

    const STATUS_FULLY_RECONCILED = 'fully_reconciled';

    use BelongsToTenant;
    use HasFactory;

    protected $table = 'bank_statements';

    protected $primaryKey = 'statement_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'statement_id',
        'tenant_id',
        'bank_name',
        'account_number',
        'statement_date',
        'total_credits_bdt',
        'total_debits_bdt',
        'status',
        'reconciliation_status',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'statement_date' => 'date',
            'total_credits_bdt' => 'float',
            'total_debits_bdt' => 'float',
            'created_at' => 'datetime',
            'reconciliation_status' => 'string',
        ];
    }

    public static function statuses(): array
    {
        return [
            self::STATUS_UPLOADED => 'Uploaded (pending reconciliation)',
            self::STATUS_PARTIALLY_RECONCILED => 'Partially Reconciled',
            self::STATUS_FULLY_RECONCILED => 'Fully Reconciled',
        ];
    }

    public function scopeByReconciliationStatus(Builder $query, string $status): Builder
    {
        return $query->where('reconciliation_status', $status);
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class, 'statement_id', 'statement_id');
    }
}
