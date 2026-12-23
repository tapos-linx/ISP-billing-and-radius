<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Agent extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'code',
        'employee_id',
        'commission_rate_percent',
        'status',
        'contact_info',
        'address',
    ];

    protected $casts = [
        'code' => 'string',
        'commission_rate_percent' => 'decimal:2',
        'status' => 'string',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    /**
     * @return HasMany<AgentCommission, $this>
     */
    public function commissions(): HasMany
    {
        return $this->hasMany(AgentCommission::class, 'agent_id');
    }
}
