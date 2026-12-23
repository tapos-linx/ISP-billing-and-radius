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
 * P2-7: Fraud Detection Velocity Check Model
 *
 * @property Carbon|null $window_start
 * @property Carbon|null $window_end
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class VelocityCheck extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'velocity_checks';

    protected $primaryKey = 'check_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'check_id',
        'tenant_id',
        'subscriber_id',
        'check_type',
        'count',
        'time_window_minutes',
        'threshold',
        'exceeded',
        'window_start',
        'window_end',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'count' => 'integer',
            'time_window_minutes' => 'integer',
            'threshold' => 'float',
            'exceeded' => 'boolean',
            'window_start' => 'datetime',
            'window_end' => 'datetime',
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
