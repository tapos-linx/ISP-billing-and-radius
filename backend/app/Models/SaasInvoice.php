<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P2-5: SaaS Subscription Management Models
 */
class SaasInvoice extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'saas_invoices';

    protected $primaryKey = 'invoice_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'invoice_id',
        'tenant_id',
        'subscription_id',
        'subtotal_bdt',
        'tax_bdt',
        'total_bdt',
        'currency',
        'status',
        'issued_at',
        'due_at',
        'paid_at',
        'line_items',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'subtotal_bdt' => 'float',
            'tax_bdt' => 'float',
            'total_bdt' => 'float',
            'issued_at' => 'datetime',
            'due_at' => 'datetime',
            'paid_at' => 'datetime',
            'line_items' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(SaasSubscription::class, 'subscription_id', 'subscription_id');
    }
}
