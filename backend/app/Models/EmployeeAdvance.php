<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeAdvance extends Model
{
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'employee_id',
        'advance_amount_bdt',
        'interest_rate_percent',
        'principal_paid_bdt',
        'interest_paid_bdt',
        'advance_date',
        'due_date',
        'status',
        'purpose',
        'created_by',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'advance_amount_bdt' => 'decimal:2',
        'interest_rate_percent' => 'decimal:2',
        'principal_paid_bdt' => 'decimal:2',
        'interest_paid_bdt' => 'decimal:2',
        'advance_date' => 'date',
        'due_date' => 'date',
        'status' => 'string',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (EmployeeAdvance $advance): void {
            if ($advance->tenant_id === null && $advance->employee_id !== null) {
                $employee = Employee::withoutGlobalScopes()->find($advance->employee_id);
                if ($employee instanceof Employee && $employee->tenant_id !== null) {
                    $advance->tenant_id = (int) $employee->tenant_id;
                }
            }
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
