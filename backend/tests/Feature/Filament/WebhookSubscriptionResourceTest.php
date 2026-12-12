<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Models\Tenant;
use App\Models\WebhookSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;

use Tests\TestCase;

class WebhookSubscriptionResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->subscription = WebhookSubscription::factory()->create(['tenant_id' => $this->tenant->id]);
    }

    /** @test */
    public function tenant_can_view_webhook_subscriptions()
    {
        actingAs($this->tenant->user)

            ->get('/filament/webhook-subscription')
            ->assertStatus(200);
    }

    /** @test */
    public function tenant_can_create_webhook_subscription()
    {
        actingAs($this->tenant->user)

            ->post('/filament/webhook-subscription/create', [
                'target_url' => 'https://example.com/webhook',
                'events' => ['package_created'],
                'secret' => 'whsec_test123',
                'is_active' => 'active',
            ])
            ->assertRedirect('/filament/webhook-subscription');
    }

    /** @test */
    public function unauthorized_user_cannot_view_webhook_subscriptions()
    {
        $response = get('/filament/webhook-subscription');

        $response->assertStatus(403);
    }

    /** @test */
    public function tenant_can_edit_own_webhook_subscription()
    {
        actingAs($this->tenant->user)

            ->put("/filament/webhook-subscription/{$this->subscription->subscription_id}/edit", [
                'target_url' => 'https://example.com/updated-webhook',
                'is_active' => 'inactive',
            ])
            ->assertRedirect('/filament/webhook-subscription');
    }

    /** @test */
    public function unauthorized_user_cannot_edit_webhook_subscription()
    {
        $response = put("/filament/webhook-subscription/{$this->subscription->subscription_id}/edit");

        $response->assertStatus(403);
    }

    /** @test */
    public function tenant_can_delete_own_webhook_subscription()
    {
        actingAs($this->tenant->user)

            ->delete("/filament/webhook-subscription/{$this->subscription->subscription_id}")

            ->assertRedirect('/filament/webhook-subscription');
    }

    /** @test */
    public function unauthorized_user_cannot_delete_webhook_subscription()
    {
        $response = delete("/filament/webhook-subscription/{$this->subscription->subscription_id}");

        $response->assertStatus(403);
    }
}
