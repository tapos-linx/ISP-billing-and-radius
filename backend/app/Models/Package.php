<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Package Model - represents a service package/tariff plan
 *
 * @property int $package_id
 * @property int $tenant_id
 * @property string $name
 * @property string $rate_limit
 * @property float $price_bdt
 * @property int $validity_days
 * @property int $data_limit_gb
 * @property Carbon|null $created_at
 */
class Package extends Model
{
    use HasFactory;
    use BelongsToTenant;

    protected $table = 'packages';

    protected $primaryKey = 'package_id';

    public $timestamps = false;

    protected $fillable = [
        'tenant_id',
        'name',
        'rate_limit',
        'price_bdt',
        'validity_days',
        'data_limit_gb',
        'description',
        'vat_rate_percent',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'price_bdt' => 'decimal:2',
            'validity_days' => 'integer',
            'data_limit_gb' => 'integer',
            'vat_rate_percent' => 'decimal:2',
            'created_at' => 'datetime',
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
}
