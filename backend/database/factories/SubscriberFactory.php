<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Branch;
use App\Models\DistributionBox;
use App\Models\Subscriber;
use App\Models\Subzone;
use App\Models\Zone;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Laravel 11 factory for the Subscriber model (Citus-distributed subscribers table).
 *
 * @extends Factory<Subscriber>
 */
class SubscriberFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'username' => fake()->unique()->userName(),
            'status' => 'active',
            'zone_id' => null,
            'subzone_id' => null,
            'branch_id' => null,
            'box_id' => null,
            'port_number' => null,
        ];
    }

    /**
     * Indicate that the subscriber is suspended.
     */
    public function suspended(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'suspended',
        ]);
    }

    /**
     * Indicate the subscriber is in a geographic hierarchy location.
     */
    public function inZone(string $zoneCode, ?string $subzoneCode = null, ?string $branchCode = null, ?string $boxCode = null, int $portNumber = 1): static
    {
        $zone = Zone::where('code', $zoneCode)->first();
        $subzone = $subzoneCode ? Subzone::where('code', $subzoneCode)->first() : null;
        $branch = $branchCode ? Branch::where('code', $branchCode)->first() : null;
        $box = $boxCode ? DistributionBox::where('code', $boxCode)->first() : null;

        return $this->state(function (array $attributes) use ($zone, $subzone, $branch, $box, $portNumber) {
            return [
                'zone_id' => $zone?->zone_id,
                'subzone_id' => $subzone?->subzone_id,
                'branch_id' => $branch?->branch_id,
                'box_id' => $box?->box_id,
                'port_number' => $portNumber,
            ];
        });
    }
}
