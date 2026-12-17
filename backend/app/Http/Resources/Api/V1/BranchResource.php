<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;





use App\Models\DistributionBox;
use Carbon\Carbon;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
/**
 * P0-4: Geographic Hierarchy - Branch API Resource
 *
 * Third-level geographic division within a subzone.
 *
 * @property int $branch_id
 * @property int $tenant_id
 * @property int $subzone_id
 * @property string $code
 * @property string $name
 * @property string|null $address
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $manager_name
 * @property string $status
 * @property float|null $latitude
 * @property float|null $longitude
 * @property array|null $metadata
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Collection<int, DistributionBox> $distributionBoxes
 * @property int $active_boxes_count
 * @property int $total_ports
 * @property int $used_ports
 * @property int $available_ports
 * @property float $utilization_percentage
 * @property bool $is_full
 */
class BranchResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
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
