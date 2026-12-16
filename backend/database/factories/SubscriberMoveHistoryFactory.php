<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SubscriberMoveHistory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Laravel 11 factory for the SubscriberMoveHistory model.
 *
 * @extends Factory<SubscriberMoveHistory>
 */
class SubscriberMoveHistoryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => 1,
            'subscriber_id' => (string) Str::uuid(),
            'from_zone_id' => null,
            'from_subzone_id' => null,
            'from_branch_id' => null,
            'from_box_id' => null,
            'to_zone_id' => null,
            'to_subzone_id' => null,
            'to_branch_id' => null,
            'to_box_id' => null,
            'reason' => 'relocation',
            'notes' => null,
            'status' => 'pending',
            'requested_by_user_id' => null,
            'approved_by_user_id' => null,
        ];
    }

    /**
     * Indicate that the move is approved.
     */
    public function approved(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'approved',
            'approved_by_user_id' => 1,
        ]);
    }

    /**
     * Indicate that the move is in progress.
     */
    public function inProgress(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'in_progress',
        ]);
    }

    /**
     * Indicate that the move is completed.
     */
    public function completed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'completed',
            'completed_at' => now(),
        ]);
    }

    /**
     * Indicate a capacity optimization move.
     */
    public function capacityOptimization(): static
    {
        return $this->state(fn (array $attributes) => [
            'reason' => 'capacity_optimization',
        ]);
    }

    /**
     * Indicate a technician request move.
     */
    public function technicianRequest(): static
    {
        return $this->state(fn (array $attributes) => [
            'reason' => 'technician_request',
        ]);
    }
}
