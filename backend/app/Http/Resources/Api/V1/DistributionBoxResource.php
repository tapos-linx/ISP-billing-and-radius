<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * P0-4: Geographic Hierarchy - Distribution Box API Resource
 *
 * Physical distribution point within a branch with port capacity/utilization.
 */
class DistributionBoxResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'status' => 'success',
            'data' => [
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
            ],
            'error' => null,
            'meta' => [
                'available_ports' => $this->available_ports,
                'utilization_percentage' => $this->utilization_percentage,
                'is_full' => $this->is_full,
                'is_near_capacity' => $this->is_near_capacity,
            ],
        ];
    }
}
