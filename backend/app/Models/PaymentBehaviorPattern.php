<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P2-8: Payment Behavior Pattern Model
 *
 * @property Carbon|null $period_start
 * @property Carbon|null $period_end
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PaymentBehaviorPattern extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'payment_behavior_patterns';

    protected $primaryKey = 'pattern_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'pattern_id',
        'tenant_id',
        'subscriber_id',
        'pattern_type',
        'value',
        'period_start',
        'period_end',
        'details',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'value' => 'float',
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'details' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id', 'subscriber_id');
    }
}
