<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * P0-4: Geographic Hierarchy - Branch API Resource
 *
 * Third-level geographic division within a subzone.
 */
class BranchResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'status' => 'success',
            'data' => [
                'branch_id' => $this->branch_id,
                'tenant_id' => $this->tenant_id,
                'subzone_id' => $this->subzone_id,
                'code' => $this->code,
                'name' => $this->name,
                'address' => $this->address,
                'phone' => $this->phone,
                'email' => $this->email,
                'manager_name' => $this->manager_name,
                'status' => $this->status,
                'latitude' => $this->latitude,
                'longitude' => $this->longitude,
                'metadata' => $this->metadata,
                'created_at' => $this->created_at?->toISOString(),
                'updated_at' => $this->updated_at?->toISOString(),
            ],
            'error' => null,
            'meta' => [
                'boxes_count' => $this->whenLoaded('distributionBoxes', $this->distributionBoxes->count() ?? 0),
                'active_boxes_count' => $this->active_boxes_count,
                'total_ports' => $this->total_ports,
                'used_ports' => $this->used_ports,
                'available_ports' => $this->available_ports,
                'utilization_percentage' => $this->utilization_percentage,
                'is_full' => $this->is_full,
            ],
        ];
    }
}
