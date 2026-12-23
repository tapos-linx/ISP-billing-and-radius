<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Expense extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'expenses';

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public $timestamps = true;

    protected $fillable = [
        'expense_id',
        'expense_category_id',
        'tenant_id',
        'reference_number',
        'amount_bdt',
        'vat_amount_bdt',
        'total_bdt',
        'description',
        'paid_by',
        'payment_method',
        'expense_date',
        'payment_date',
        'is_reimbursable',
        'is_tax_deductible',
    ];

    protected $casts = [
        'amount_bdt' => 'decimal:2',
        'vat_amount_bdt' => 'decimal:2',
        'total_bdt' => 'decimal:2',
        'is_reimbursable' => 'boolean',
        'is_tax_deductible' => 'boolean',
        'expense_date' => 'date',
        'payment_date' => 'date',
    ];

    /**
     * Get the expense category
     */
    public function expenseCategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    /**
     * Get the tenant
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
