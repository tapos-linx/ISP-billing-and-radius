<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LedgerEntry extends Model
{
    use BelongsToTenant;

    protected $table = 'ledger_entries';

    public $timestamps = false;

    protected $fillable = [
        'journal_entry_id',
        'account_id',
        'invoice_id',
        'payment_id',
        'subscriber_id',
        'tenant_id',
        'debit_bdt',
        'credit_bdt',
        'description',
        'posted_at',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'debit_bdt' => 'float',
        'credit_bdt' => 'float',
        'posted_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id', 'journal_entry_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id', 'invoice_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id', 'payment_id');
    }

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function scopeDebits(Builder $query): Builder
    {
        return $query->where('debit_bdt', '>', 0);
    }

    public function scopeCredits(Builder $query): Builder
    {
        return $query->where('credit_bdt', '>', 0);
    }
}
