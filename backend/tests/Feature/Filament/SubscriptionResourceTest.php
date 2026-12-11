<?php

namespace Tests\Feature\Filament;

use Tests\TestCase;
use App\Models\Subscriber;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\actingAs;

class SubscriptionResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->subscriber = Subscriber::factory()->create(['tenant_id' => $this->tenant->id]);
    }

    /** @test */
    public function tenant_can_view_subscribers()
    {
        actingAs($this->tenant->user)

            ->get('/filament/subscription')
            ->assertStatus(200);
    }

    /** @test */
    public function tenant_can_create_subscriber()
    {
        actingAs($this->tenant->user)

            ->post('/filament/subscription/create', [
                'username' => 'testuser',
                'status' => 'active',
                'tenant_id' => $this->tenant->id,
            ])
            ->assertRedirect('/filament/subscription');
    }

    /** @test */
    public function unauthorized_user_cannot_view_subscribers()
    {
        $response = get('/filament/subscription');

        $response->assertStatus(403);
    }

    /** @test */
    public function tenant_can_edit_own_subscriber()
    {
        actingAs($this->tenant->user)

            ->put("/filament/subscription/{$this->subscriber->subscriber_id}/edit", [
                'username' => 'updateduser',
                'status' => 'suspended',
            ])
            ->assertRedirect('/filament/subscription');
    }

    /** @test */
    public function unauthorized_user_cannot_edit_subscriber()
    {
        $response = put("/filament/subscription/{$this->subscriber->subscriber_id}/edit");

        $response->assertStatus(403);
    }

    /** @test */
    public function tenant_can_delete_own_subscriber()
    {
        actingAs($this->tenant->user)

            ->delete("/filament/subscription/{$this->subscriber->subscriber_id}")

            ->assertRedirect('/filament/subscription');

        $this->assertDatabaseMissing('subscribers', ['id' => $this->subscriber->id]);
    }

    /** @test */
    public function unauthorized_user_cannot_delete_subscriber()
    {
        $response = delete("/filament/subscription/{$this->subscriber->subscriber_id}");

        $response->assertStatus(403);
    }
}