<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JournalEntry extends Model
{
    protected $table = 'journal_entries';

    public $timestamps = true;

    protected $fillable = [
        'journal_entry_id',
        'tenant_id',
        'reference_type',
        'reference_id',
        'description',
        'posted_at',
        'is_reversed',
        'reversed_by',
        'reversed_at',
    ];

    protected $casts = [
        'posted_at' => 'datetime',
        'is_reversed' => 'boolean',
        'reversed_at' => 'datetime',
    ];

    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'journal_entry_id', 'journal_entry_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function getDebitTotalAttribute(): float
    {
        return (float) $this->entries()->sum('debit_bdt');
    }

    public function getCreditTotalAttribute(): float
    {
        return (float) $this->entries()->sum('credit_bdt');
    }

    public function getIsBalancedAttribute(): bool
    {
        return abs($this->debit_total - $this->credit_total) <= 0.01;
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForTenant(Builder $query, int $tenantId)
    {
        return $query->where('tenant_id', $tenantId);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeBalanced(Builder $query)
    {
        return $query->whereRaw('ABS((SELECT SUM(debit_bdt) FROM ledger_entries le WHERE le.journal_entry_id = journal_entries.journal_entry_id) - (SELECT SUM(credit_bdt) FROM ledger_entries le WHERE le.journal_entry_id = journal_entries.journal_entry_id)) <= 0.01');
    }
}
