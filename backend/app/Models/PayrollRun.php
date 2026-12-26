<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollRun extends Model
{
    use BelongsToTenant;
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'payroll_runs';

    /**
     * Workflow/ledger fields (`status`, `journal_entry_id`, `posted_at`) are
     * intentionally excluded from mass assignment.
     *
     * @var list<string>
     */
    protected $fillable = [
        'run_id',
        'tenant_id',
        'period_year',
        'period_month',
        'total_base_salary_bdt',
        'total_allowances_bdt',
        'total_commission_bdt',
        'total_fixed_deduction_bdt',
        'total_advance_deduction_bdt',
        'total_net_pay_bdt',
        'staff_count',
        'generated_by',
        'notes',
    ];

    protected $attributes = [
        'status' => self::STATUS_DRAFT,
        'total_base_salary_bdt' => '0.00',
        'total_allowances_bdt' => '0.00',
        'total_commission_bdt' => '0.00',
        'total_fixed_deduction_bdt' => '0.00',
        'total_advance_deduction_bdt' => '0.00',
        'total_net_pay_bdt' => '0.00',
        'staff_count' => 0,
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'period_year' => 'integer',
        'period_month' => 'integer',
        'total_base_salary_bdt' => 'decimal:2',
        'total_allowances_bdt' => 'decimal:2',
        'total_commission_bdt' => 'decimal:2',
        'total_fixed_deduction_bdt' => 'decimal:2',
        'total_advance_deduction_bdt' => 'decimal:2',
        'total_net_pay_bdt' => 'decimal:2',
        'staff_count' => 'integer',
        'generated_by' => 'integer',
        'posted_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function generatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PayrollRunItem::class, 'payroll_run_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id', 'journal_entry_id');
    }
}
