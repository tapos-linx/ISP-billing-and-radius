<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollRunItem extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'payroll_run_items';

    protected $fillable = [
        'tenant_id',
        'payroll_run_id',
        'user_id',
        'salary_structure_id',
        'base_salary_bdt',
        'allowances_bdt',
        'collection_commission_bdt',
        'new_connection_commission_bdt',
        'fixed_deduction_bdt',
        'advance_deduction_bdt',
        'gross_pay_bdt',
        'net_pay_bdt',
        'metadata',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'payroll_run_id' => 'integer',
        'user_id' => 'integer',
        'salary_structure_id' => 'integer',
        'base_salary_bdt' => 'decimal:2',
        'allowances_bdt' => 'decimal:2',
        'collection_commission_bdt' => 'decimal:2',
        'new_connection_commission_bdt' => 'decimal:2',
        'fixed_deduction_bdt' => 'decimal:2',
        'advance_deduction_bdt' => 'decimal:2',
        'gross_pay_bdt' => 'decimal:2',
        'net_pay_bdt' => 'decimal:2',
        'metadata' => 'array',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function payrollRun(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function salaryStructure(): BelongsTo
    {
        return $this->belongsTo(StaffSalaryStructure::class, 'salary_structure_id');
    }
}
