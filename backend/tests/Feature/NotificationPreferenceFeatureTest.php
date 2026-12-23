<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\NotificationPreference;
use App\Models\Subscriber;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * P1-16: Advanced notification preferences (NotificationPreference model /
 * NotificationController preferences endpoints).
 */
class NotificationPreferenceFeatureTest extends TestCase
{
    use AuthenticatesApiUsers;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    private function createSubscriber(int $tenantId, string $username): string
    {
        $subscriberId = (string) Str::uuid();

        Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $subscriberId,
            'tenant_id' => $tenantId,
            'username' => $username,
            'status' => 'active',
        ]);

        return $subscriberId;
    }

    public function test_preferences_store_returns_401_when_unauthenticated(): void
    {
        $this->postJson('/api/v1/notifications/preferences', [
            'subscriber_id' => (string) Str::uuid(),
            'channel' => 'sms',
        ])->assertStatus(401);
    }

    public function test_preferences_store_returns_422_for_invalid_channel(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);
        $subscriberId = $this->createSubscriber(1, 'sub_validation');

        $this->postJson('/api/v1/notifications/preferences', [
            'subscriber_id' => $subscriberId,
            'channel' => 'fax',
        ], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['channel']);
    }

    public function test_preferences_store_returns_422_for_unknown_subscriber(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        $this->postJson('/api/v1/notifications/preferences', [
            'subscriber_id' => (string) Str::uuid(),
            'channel' => 'sms',
        ], $headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['subscriber_id']);
    }

    public function test_preferences_happy_path_create_and_read(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);
        $subscriberId = $this->createSubscriber(1, 'sub_happy');

        $this->postJson('/api/v1/notifications/preferences', [
            'subscriber_id' => $subscriberId,
            'channel' => 'sms',
            'enabled' => true,
            'priority' => 10,
            'quiet_hours' => ['start' => '22:00', 'end' => '08:00', 'timezone' => 'Asia/Dhaka'],
        ], $headers)
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.channel', 'sms')
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.priority', 10);

        $this->getJson("/api/v1/notifications/preferences/{$subscriberId}", $headers)
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.channel', 'sms')
            ->assertJsonPath('data.0.enabled', true);

        $this->getJson("/api/v1/notifications/preferences/{$subscriberId}/channels", $headers)
            ->assertStatus(200)
            ->assertJsonPath('success', true);
    }

    public function test_preferences_are_scoped_by_tenant(): void
    {
        $subscriberT1 = $this->createSubscriber(1, 'sub_t1');
        $subscriberT2 = $this->createSubscriber(2, 'sub_t2');

        NotificationPreference::withoutGlobalScopes()->create([
            'tenant_id' => 1,
            'subscriber_id' => $subscriberT1,
            'channel' => 'email',
            'enabled' => true,
            'priority' => 5,
        ]);

        $tenant1Headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);
        $tenant2Headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 2);

        // Tenant 1 sees only its own preferences.
        $this->getJson("/api/v1/notifications/preferences/{$subscriberT1}", $tenant1Headers)
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // Tenant 2 sees no preferences for tenant 1's subscriber (scoped isolation).
        $this->getJson("/api/v1/notifications/preferences/{$subscriberT1}", $tenant2Headers)
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }
}
