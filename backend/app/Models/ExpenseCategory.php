<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpenseCategory extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'expense_categories';

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public $timestamps = true;

    protected $fillable = [
        'code',
        'name',
        'type',
        'is_active',
        'tenant_id',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'tenant_id' => 'integer',
        ];
    }

    /**
     * Normalize scope to active only
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Find active category by code
     */
    public static function findByCode(string $code, int $tenantId = 1): ?self
    {
        return static::query()
            ->active()
            ->where('code', $code)
            ->where('tenant_id', $tenantId)
            ->first();
    }

    /**
     * Get expenses for this category
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'expense_category_id');
    }
}
