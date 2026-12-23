<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeLoan extends Model
{
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'employee_id',
        'loan_amount_bdt',
        'interest_rate_percent',
        'principal_paid_bdt',
        'interest_paid_bdt',
        'start_date',
        'due_date',
        'status',
        'purpose',
        'created_by',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'loan_amount_bdt' => 'decimal:2',
        'interest_rate_percent' => 'decimal:2',
        'principal_paid_bdt' => 'decimal:2',
        'interest_paid_bdt' => 'decimal:2',
        'start_date' => 'date',
        'due_date' => 'date',
        'status' => 'string',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (EmployeeLoan $loan): void {
            if ($loan->tenant_id === null && $loan->employee_id !== null) {
                $employee = Employee::withoutGlobalScopes()->find($loan->employee_id);
                if ($employee instanceof Employee && $employee->tenant_id !== null) {
                    $loan->tenant_id = (int) $employee->tenant_id;
                }
            }
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
