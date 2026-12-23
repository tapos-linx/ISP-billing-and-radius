<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * P2-01: Reseller Fund Transfer Model
 *
 * Represents a fund transfer between reseller wallets with maker-checker approval.
 * Every transfer creates a corresponding double-entry ledger entry for auditability.
 */
class FundTransfer extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'fund_transfers';

    protected $primaryKey = 'id';

    public $incrementing = true;

    protected $keyType = 'int';

    public $timestamps = true;

    protected $fillable = [
        'journal_entry_id',
        'tenant_id',
        'from_wallet_id',
        'to_wallet_id',
        'amount_bdt',
        'reference_id',
        'maker_id',
        'checker_id',
        'status',
        'description',
        'created_at',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'amount_bdt' => 'float',
        'maker_id' => 'integer',
        'checker_id' => 'integer',
        'created_at' => 'datetime',
    ];

    public function getTransferIdAttribute(): string
    {
        return (string) $this->getKey();
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    /**
     * Get the maker user who created the transfer.
     */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'maker_id');
    }

    /**
     * Get the checker user who approved the transfer.
     */
    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checker_id');
    }

    /**
     * Get the from (source) reseller wallet.
     */
    public function fromWallet(): BelongsTo
    {
        return $this->belongsTo(ResellerWallet::class, 'from_wallet_id', 'wallet_id');
    }

    /**
     * Get the to (destination) reseller wallet.
     */
    public function toWallet(): BelongsTo
    {
        return $this->belongsTo(ResellerWallet::class, 'to_wallet_id', 'wallet_id');
    }

    /**
     * Get the ledger entry associated with this transfer.
     */
    public function ledgerEntry(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class, 'journal_entry_id');
    }

    /**
     * Scope to filter by status.
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    /**
     * Scope to filter by approved.
     */
    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', 'approved');
    }

    /**
     * Scope to filter by rejected.
     */
    public function scopeRejected(Builder $query): Builder
    {
        return $query->where('status', 'rejected');
    }

    /**
     * Scope to filter by completed.
     */
    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', 'completed');
    }

    /**
     * Generate a unique reference ID for idempotency.
     */
    public static function generateReferenceId(): string
    {
        return 'FT-'.Str::upper(Str::random(8));
    }
}
