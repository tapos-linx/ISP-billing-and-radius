<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;



use Carbon\Carbon;
use Illuminate\Support\Collection;
use App\Models\Subzone;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * P0-4: Geographic Hierarchy - Zone API Resource
 *
 * Top-level geographic division within a tenant.
 *
 * @property int $zone_id
 * @property int $tenant_id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property string $status
 * @property float|null $latitude
 * @property float|null $longitude
 * @property array|null $metadata
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Collection<int, Subzone> $subzones
 * @property int $active_branches_count
 * @property int $active_boxes_count
 * @property int $total_ports
 * @property int $used_ports
 * @property int $available_ports
 * @property float $utilization_percentage
 */
class ZoneResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'zone_id' => $this->zone_id,
            'tenant_id' => $this->tenant_id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'status' => $this->status,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'metadata' => $this->metadata,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'meta' => [
                'subzones_count' => $this->whenLoaded('subzones', $this->subzones->count() ?? 0),
                'active_branches_count' => $this->active_branches_count,
                'active_boxes_count' => $this->active_boxes_count,
                'total_ports' => $this->total_ports,
                'used_ports' => $this->used_ports,
                'available_ports' => $this->available_ports,
                'utilization_percentage' => $this->utilization_percentage,
            ],
        ];
    }
}
