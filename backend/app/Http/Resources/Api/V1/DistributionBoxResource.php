<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use Carbon\Carbon;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * P0-4: Geographic Hierarchy - Distribution Box API Resource
 *
 * Physical distribution point within a branch with port capacity/utilization.
 */
/**
 * @property int $box_id
 * @property int $tenant_id
 * @property int $branch_id
 * @property string $code
 * @property string $name
 * @property string|null $address
 * @property int $total_ports
 * @property int $used_ports
 * @property int $reserved_ports
 * @property string $box_type
 * @property string $status
 * @property float|null $latitude
 * @property float|null $longitude
 * @property string|null $notes
 * @property array|null $metadata
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property int $available_ports
 * @property float $utilization_percentage
 * @property bool $is_full
 * @property bool $is_near_capacity
 */
class DistributionBoxResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'box_id' => $this->box_id,
            'tenant_id' => $this->tenant_id,
            'branch_id' => $this->branch_id,
            'code' => $this->code,
            'name' => $this->name,
            'address' => $this->address,
            'total_ports' => $this->total_ports,
            'used_ports' => $this->used_ports,
            'reserved_ports' => $this->reserved_ports,
            'box_type' => $this->box_type,
            'status' => $this->status,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'notes' => $this->notes,
            'metadata' => $this->metadata,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'meta' => [
                'available_ports' => $this->available_ports,
                'utilization_percentage' => $this->utilization_percentage,
                'is_full' => $this->is_full,
                'is_near_capacity' => $this->is_near_capacity,
            ],
        ];
    }
}
