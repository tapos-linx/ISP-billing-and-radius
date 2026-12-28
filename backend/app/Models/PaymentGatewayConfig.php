<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tenant-scoped configuration for payment gateways (bKash, Nagad, SSLCommerz, aamarPay, Stripe).
 *
 * `credentials` and `webhook_secret_encrypted` are encrypted at rest and hidden
 * from array/JSON serialization to prevent credential leakage.
 */
class PaymentGatewayConfig extends Model
{
    use BelongsToTenant;

    protected $table = 'payment_gateway_configs';

    protected $primaryKey = 'id';

    public $incrementing = true;

    protected $keyType = 'int';

    public $timestamps = true;

    protected $fillable = [
        'tenant_id',
        'provider',
        'is_active',
        'is_sandbox',
        'credentials',
        'webhook_secret_encrypted',
    ];

    protected $hidden = [
        'credentials',
        'webhook_secret_encrypted',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'is_active' => 'boolean',
            'is_sandbox' => 'boolean',
            'credentials' => 'encrypted:array',
            'webhook_secret_encrypted' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
