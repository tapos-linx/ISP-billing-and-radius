<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffSalaryStructure extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'staff_salary_structures';

    protected $fillable = [
        'tenant_id',
        'user_id',
        'base_salary_bdt',
        'house_rent_bdt',
        'medical_allowance_bdt',
        'conveyance_allowance_bdt',
        'other_allowance_bdt',
        'fixed_deduction_bdt',
        'effective_from',
        'effective_to',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'user_id' => 'integer',
        'base_salary_bdt' => 'decimal:2',
        'house_rent_bdt' => 'decimal:2',
        'medical_allowance_bdt' => 'decimal:2',
        'conveyance_allowance_bdt' => 'decimal:2',
        'other_allowance_bdt' => 'decimal:2',
        'fixed_deduction_bdt' => 'decimal:2',
        'effective_from' => 'date',
        'effective_to' => 'date',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
