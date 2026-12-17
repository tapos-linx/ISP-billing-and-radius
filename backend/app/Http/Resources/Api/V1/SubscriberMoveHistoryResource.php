<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;


use Illuminate\Http\Resources\Json\JsonResource;
use Carbon\Carbon;

/**
 * P0-4: Geographic Hierarchy - Subscriber Move History API Resource
 *
 * Tracks subscriber location changes across the geographic hierarchy.
 *
 * @property int $move_id
 * @property int $tenant_id
 * @property string $subscriber_id
 * @property int|null $from_zone_id
 * @property int|null $from_subzone_id
 * @property int|null $from_branch_id
 * @property int|null $from_box_id
 * @property int|null $to_zone_id
 * @property int|null $to_subzone_id
 * @property int|null $to_branch_id
 * @property int|null $to_box_id
 * @property string $reason
 * @property string|null $notes
 * @property int|null $requested_by_user_id
 * @property int|null $approved_by_user_id
 * @property string $status
 * @property Carbon|null $scheduled_at
 * @property Carbon|null $completed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 *
 * @method string getReasonLabel()
 * @method string getStatusLabel()
 * @method bool isPending()
 * @method bool isApproved()
 * @method bool isCompleted()
 * @method bool canBeCancelled()
 */
class SubscriberMoveHistoryResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'move_id' => $this->move_id,
            'tenant_id' => $this->tenant_id,
            'subscriber_id' => $this->subscriber_id,
            'from_zone_id' => $this->from_zone_id,
            'from_subzone_id' => $this->from_subzone_id,
            'from_branch_id' => $this->from_branch_id,
            'from_box_id' => $this->from_box_id,
            'to_zone_id' => $this->to_zone_id,
            'to_subzone_id' => $this->to_subzone_id,
            'to_branch_id' => $this->to_branch_id,
            'to_box_id' => $this->to_box_id,
            'reason' => $this->reason,
            'reason_label' => $this->getReasonLabel(),
            'status' => $this->status,
            'status_label' => $this->getStatusLabel(),
            'notes' => $this->notes,
            'requested_by_user_id' => $this->requested_by_user_id,
            'approved_by_user_id' => $this->approved_by_user_id,
            'scheduled_at' => $this->scheduled_at?->toISOString(),
            'completed_at' => $this->completed_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'meta' => [
                'is_pending' => $this->isPending(),
                'is_approved' => $this->isApproved(),
                'is_completed' => $this->isCompleted(),
                'can_be_cancelled' => $this->canBeCancelled(),
            ],
        ];
    }
}
