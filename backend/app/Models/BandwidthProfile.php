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
 * BandwidthProfile Model - represents a bandwidth rate-limit profile
 *
 * @property int $profile_id
 * @property int $tenant_id
 * @property string $name
 * @property int $download_kbps
 * @property int $upload_kbps
 * @property Carbon|null $created_at
 */
class BandwidthProfile extends Model
{
    use HasFactory;
    use BelongsToTenant;

    protected $table = 'bandwidth_profiles';

    protected $primaryKey = 'profile_id';

    public $timestamps = false;

    protected $fillable = [
        'tenant_id',
        'name',
        'download_kbps',
        'upload_kbps',
        'description',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'download_kbps' => 'integer',
            'upload_kbps' => 'integer',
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

    /**
     * Get download rate as string (e.g., "20M" or "20000k")
     */
    public function getDownloadRateString(): string
    {
        if ($this->download_kbps >= 1000000) {
            return ($this->download_kbps / 1000000).'M';
        }

        return $this->download_kbps.'k';
    }

    /**
     * Get upload rate as string (e.g., "20M" or "20000k")
     */
    public function getUploadRateString(): string
    {
        if ($this->upload_kbps >= 1000000) {
            return ($this->upload_kbps / 1000000).'M';
        }

        return $this->upload_kbps.'k';
    }

    /**
     * Get MikroTik Rate-Limit format string (rx/tx)
     */
    public function getMikrotikRateLimit(): string
    {
        return $this->getUploadRateString().'/'.$this->getDownloadRateString();
    }
}
