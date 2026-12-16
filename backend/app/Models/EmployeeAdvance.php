<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeAdvance extends Model
{
    use HasFactory;

    protected $fillable = [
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
        'advance_amount_bdt' => 'decimal:2',
        'interest_rate_percent' => 'decimal:2',
        'principal_paid_bdt' => 'decimal:2',
        'interest_paid_bdt' => 'decimal:2',
        'advance_date' => 'date',
        'due_date' => 'date',
        'status' => 'string',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
