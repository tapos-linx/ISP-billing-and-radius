<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Phase 5: Fiber Path Model (GeoJSON LineString geometry).
 */
class FiberPath extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'fiber_paths';

    protected $fillable = [
        'fiber_path_id',
        'tenant_id',
        'code',
        'name',
        'path_type',
        'source_type',
        'source_id',
        'target_type',
        'target_id',
        'geometry',
        'length_meters',
        'fiber_cores',
        'status',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'source_id' => 'integer',
            'target_id' => 'integer',
            'geometry' => 'array',
            'length_meters' => 'decimal:2',
            'fiber_cores' => 'integer',
            'metadata' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (self $path): void {
            if (empty($path->fiber_path_id)) {
                $path->fiber_path_id = (string) Str::uuid();
            }
        });

        static::saving(function (self $path): void {
            if (is_array($path->geometry)) {
                self::validateLineStringGeometry($path->geometry);
            }
        });
    }

    /**
     * Validate GeoJSON LineString geometry with bounded [longitude, latitude] pairs.
     *
     * @param  array<string, mixed>  $geometry
     */
    public static function validateLineStringGeometry(array $geometry): void
    {
        if (($geometry['type'] ?? null) !== 'LineString') {
            throw new InvalidArgumentException('Fiber path geometry type must be GeoJSON LineString.');
        }

        $coordinates = $geometry['coordinates'] ?? null;
        if (! is_array($coordinates) || count($coordinates) < 2) {
            throw new InvalidArgumentException('Fiber path LineString must contain at least 2 coordinate pairs.');
        }

        foreach ($coordinates as $index => $point) {
            if (! is_array($point) || count($point) < 2 || ! is_numeric($point[0]) || ! is_numeric($point[1])) {
                throw new InvalidArgumentException("Invalid coordinate pair at index {$index}.");
            }

            $lng = (string) $point[0];
            $lat = (string) $point[1];

            if (! is_numeric($lng) || ! is_numeric($lat)) {
                throw new InvalidArgumentException("Non-finite coordinate pair at index {$index}.");
            }

            if (bccomp($lng, '-180', 7) < 0 || bccomp($lng, '180', 7) > 0) {
                throw new InvalidArgumentException("Longitude out of bounds [-180, 180] at index {$index}.");
            }

            if (bccomp($lat, '-90', 7) < 0 || bccomp($lat, '90', 7) > 0) {
                throw new InvalidArgumentException("Latitude out of bounds [-90, 90] at index {$index}.");
            }
        }
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
