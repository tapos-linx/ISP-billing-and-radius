<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * P1-15: Multi-Tier Reseller Prepaid Wallet Model
 *
 * @property Carbon|null $updated_at
 */
class ResellerWallet extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'reseller_wallets';

    protected $primaryKey = 'wallet_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'wallet_id',
        'tenant_id',
        'reseller_id',
        'balance_bdt',
        'credit_limit_bdt',
        'commission_rate_pct',
        'status',
        'updated_at',
        'parent_wallet_id',
        'hierarchy_depth',
        'override_commission_pct',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'reseller_id' => 'integer',
            'balance_bdt' => 'float',
            'credit_limit_bdt' => 'float',
            'commission_rate_pct' => 'float',
            'updated_at' => 'datetime',
            'hierarchy_depth' => 'integer',
            'override_commission_pct' => 'float',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(ResellerTransaction::class, 'wallet_id', 'wallet_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_wallet_id', 'wallet_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_wallet_id', 'wallet_id');
    }

    /**
     * Return ordered ancestor ResellerWallet instances.
     *
     * Walks up the parent chain starting from the direct parent, stopping
     * immediately on:
     *   - a null parent,
     *   - a cycle (visited wallet_id set),
     *   - reaching $maxDepth levels.
     *
     * @param  int  $maxDepth  Maximum depth to traverse (default 5)
     * @return array Ordered list of ResellerWallet instances (direct parent first)
     */
    public function ancestors(int $maxDepth = 5): array
    {
        $result = [];
        $visited = [];
        $current = $this;
        $depth = 0;

        while ($depth < $maxDepth) {
            $parent = $current->parent()->first();

            if (! $parent) {
                break;
            }

            $parentId = $parent->wallet_id;

            // Cycle protection: stop if we've already seen this wallet
            if (isset($visited[$parentId])) {
                break;
            }

            $visited[$parentId] = true;
            $result[] = $parent;

            $current = $parent;
            $depth++;
        }

        return $result;
    }
}
