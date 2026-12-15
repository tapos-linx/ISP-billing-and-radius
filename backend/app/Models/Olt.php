<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * P0-10: Optical Line Terminal (OLT) Model
 *
 * @property string $olt_id
 * @property int $tenant_id
 * @property string|null $vendor
 * @property string $name
 * @property string $ip_address
 * @property string $snmp_community
 * @property int $management_port
 * @property string $auth_user
 * @property string $auth_secret
 * @property string $status
 * @property Carbon $created_at
 */
class Olt extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'olts';

    protected $primaryKey = 'olt_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'olt_id',
        'tenant_id',
        'name',
        'vendor',
        'ip_address',
        'snmp_community',
        'management_port',
        'auth_user',
        'auth_secret',
        'status',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'management_port' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function onus(): HasMany
    {
        return $this->hasMany(Onu::class, 'olt_id', 'olt_id');
    }
}
