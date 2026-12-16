<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * P0-4: Geographic Hierarchy - Subzone API Resource
 *
 * Second-level geographic division within a zone.
 */
class SubzoneResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'status' => 'success',
            'data' => [
                'subzone_id' => $this->subzone_id,
                'tenant_id' => $this->tenant_id,
                'zone_id' => $this->zone_id,
                'code' => $this->code,
                'name' => $this->name,
                'description' => $this->description,
                'status' => $this->status,
                'latitude' => $this->latitude,
                'longitude' => $this->longitude,
                'metadata' => $this->metadata,
                'created_at' => $this->created_at?->toISOString(),
                'updated_at' => $this->updated_at?->toISOString(),
            ],
            'error' => null,
            'meta' => [
                'branches_count' => $this->whenLoaded('branches', $this->branches->count() ?? 0),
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
