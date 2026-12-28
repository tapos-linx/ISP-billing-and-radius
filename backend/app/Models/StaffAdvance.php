<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffAdvance extends Model
{
    use BelongsToTenant;
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_DISBURSED = 'disbursed';

    public const STATUS_REPAID = 'repaid';

    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'staff_advances';

    /**
     * Workflow, approval, disbursement, and repayment fields are intentionally
     * excluded from mass assignment:
     * status, repaid_amount_bdt, approved_by, approved_at, disbursed_by,
     * disbursed_at, disbursement_reference, rejection_reason.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'user_id',
        'amount_bdt',
        'advance_date',
        'recovery_month',
        'reason',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'repaid_amount_bdt' => '0.00',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'user_id' => 'integer',
        'amount_bdt' => 'decimal:2',
        'repaid_amount_bdt' => 'decimal:2',
        'advance_date' => 'date',
        'recovery_month' => 'date',
        'approved_by' => 'integer',
        'approved_at' => 'datetime',
        'disbursed_by' => 'integer',
        'disbursed_at' => 'datetime',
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

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function disbursedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disbursed_by');
    }
}
