<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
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
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'account_id');
    }

    public const CODE_CASH_MFS_CLEARING = '1010';

    public const CODE_ACCOUNTS_RECEIVABLE = '1100';

    public const CODE_NBR_VAT_OUTPUT_TAX = '2200';

    public const CODE_BROADBAND_REVENUE = '4000';

    public const CODE_GATEWAY_EXPENSE = '5100';

    public const CODE_SALES_RETURNS = '4100';

    public const CODE_LATE_FEE_REVENUE = '4200';

    public const CODE_TOPUP_REVENUE = '4000';
}
