<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LedgerAccount extends Model
{
    protected $table = 'ledger_accounts';

    public $timestamps = false;

    protected $fillable = [
        'code',
        'name',
        'type',
        'normal_balance',
        'is_active',
        'tenant_id',
        'opening_balance_bdt',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'opening_balance_bdt' => 'decimal:2',
    ];

    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'account_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeByType(Builder $query, string $type): Builder
    {
        return $query->where('type', $type);
    }

    public function getBalanceAttribute(): float
    {
        $debits = $this->entries()->sum('debit_bdt');
        $credits = $this->entries()->sum('credit_bdt');
        $opening = (float) $this->opening_balance_bdt;

        if ($this->normal_balance === 'debit') {
            return $opening + $debits - $credits;
        }

        return $opening + $credits - $debits;
    }

    public const CODE_CASH_MFS_CLEARING = '1010';

    public const CODE_ACCOUNTS_RECEIVABLE = '1100';

    public const CODE_NBR_VAT_OUTPUT_TAX = '2200';

    public const CODE_PAYROLL_PAYABLE = '2100';

    public const CODE_BROADBAND_REVENUE = '4000';

    public const CODE_GATEWAY_EXPENSE = '5100';

    public const CODE_PAYROLL_EXPENSE = '5200';

    public const CODE_SALES_RETURNS = '4100';

    public const CODE_LATE_FEE_REVENUE = '4200';

    public const CODE_TOPUP_REVENUE = '4000';
}
