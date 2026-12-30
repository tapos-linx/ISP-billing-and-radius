<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P1-5 / Phase 2: Retail POS & Field Collector Cash-in-Hand Ledger Model
 */
class CashCollection extends Model
{
    use BelongsToTenant;
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_DEPOSITED = 'deposited';

    protected $table = 'cash_collections';

    protected $primaryKey = 'collection_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = true;

    /**
     * Strictly scoped fillable attributes.
     * Workflow/audit fields (`status`, `verified_by`, `verified_at`, `deposited_by`,
     * `deposited_at`, `deposit_reference`) are intentionally excluded from mass
     * assignment and must be updated via policy-controlled reconciliation transitions.
     *
     * @var list<string>
     */
    protected $fillable = [
        'collection_id',
        'shift_id',
        'tenant_id',
        'collector_id',
        'subscriber_id',
        'invoice_id',
        'zone_id',
        'receipt_number',
        'amount_bdt',
        'idempotency_key',
        'payment_reference',
        'collected_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'collector_id' => 'integer',
            'zone_id' => 'integer',
            'verified_by' => 'integer',
            'approved_by' => 'integer',
            'rejected_by' => 'integer',
            'deposited_by' => 'integer',
            'amount_bdt' => 'decimal:2',
            'collected_at' => 'datetime',
            'verified_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'deposited_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(CashShift::class, 'shift_id', 'shift_id');
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collector_id');
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id', 'subscriber_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id', 'invoice_id');
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class, 'zone_id', 'zone_id');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function depositedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deposited_by');
    }
}
