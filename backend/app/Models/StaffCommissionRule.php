<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffCommissionRule extends Model
{
    use BelongsToTenant;
    use HasFactory;

    public const RULE_TYPE_COLLECTION = 'collection';

    public const RULE_TYPE_NEW_CONNECTION = 'new_connection';

    public const CALC_TYPE_PERCENTAGE = 'percentage';

    public const CALC_TYPE_FIXED = 'fixed';

    protected $table = 'staff_commission_rules';

    protected $fillable = [
        'tenant_id',
        'user_id',
        'rule_type',
        'calculation_type',
        'rate_percent',
        'fixed_amount_bdt',
        'min_amount_bdt',
        'max_commission_bdt',
        'effective_from',
        'effective_to',
        'is_active',
        'description',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'user_id' => 'integer',
        'rate_percent' => 'decimal:4',
        'fixed_amount_bdt' => 'decimal:2',
        'min_amount_bdt' => 'decimal:2',
        'max_commission_bdt' => 'decimal:2',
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
