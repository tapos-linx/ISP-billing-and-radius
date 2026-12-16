<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AgentCommission extends Model
{
    use HasFactory;

    protected $fillable = [
        'agent_id',
        'invoice_id',
        'commission_amount_bdt',
        'net_payable_bdt',
        'commission_type',
        'commission_rate_percent',
        'period_start',
        'period_end',
        'status',
        'description',
        'paid_by',
    ];

    protected $casts = [
        'invoice_id' => 'integer',
        'commission_amount_bdt' => 'decimal:2',
        'net_payable_bdt' => 'decimal:2',
        'commission_type' => 'string',
        'commission_rate_percent' => 'decimal:2',
        'period_start' => 'date',
        'period_end' => 'date',
        'status' => 'string',
    ];

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'agent_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id', 'invoice_id');
    }
}