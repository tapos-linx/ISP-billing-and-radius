<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\WebhookSubscription;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Laravel 11 factory for the WebhookSubscription model.
 *
 * @extends Factory<WebhookSubscription>
 */
class WebhookSubscriptionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'subscription_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'target_url' => fake()->url(),
            'events' => ['subscriber.created', 'invoice.paid'],
            'secret' => Str::random(40),
            'is_active' => true,
        ];
    }

    /**
     * Indicate that the subscription is disabled.
     */
    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
