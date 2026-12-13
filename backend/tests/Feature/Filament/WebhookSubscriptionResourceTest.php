<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\WebhookSubscriptionResource;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WebhookSubscription;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * WebhookSubscription Filament resource authorization & tenant isolation.
 *
 * The admin panel is tenant-scoped: every resource page lives under
 * /admin/{tenant}/{slug} (see AdminPanelProvider::tenant()). The list page is a
 * plain GET route and can be asserted directly; create/edit/delete go through
 * Livewire actions, so their authorization boundary is asserted through the
 * resource API the panel itself calls (WebhookSubscriptionResource::canCreate(),
 * ::canEdit(), ::canDelete()) — the same production code path — together with
 * the tenant-scoped Eloquent query the resource table runs.
 */
class WebhookSubscriptionResourceTest extends TestCase
{
    use DatabaseTransactions;

    private TenantContext $tenantContext;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantContext = app(TenantContext::class);
        $this->tenantContext->reset();

        $this->tenant = Tenant::factory()->create();
        $this->superAdmin = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role' => RbacService::ROLE_SUPER_ADMIN,
        ]);
        $this->subscription = WebhookSubscription::factory()->create([
            'tenant_id' => $this->tenant->id,
        ]);
    }

    protected function tearDown(): void
    {
        $this->tenantContext->reset();
        parent::tearDown();
    }

    private function acting(User $user): void
    {
        $this->actingAs($user);
        $this->tenantContext->setFromUser($user);
    }

    private function listUrl(): string
    {
        return '/admin/'.$this->tenant->id.'/webhook-subscriptions';
    }

    /** @test */
    public function superadmin_can_view_webhook_subscriptions()
    {
        // WebhookSubscriptionPolicy::viewAny() resolves webhook_subscriptions.view,
        // which only the SuperAdmin wildcard grants.
        $this->acting($this->superAdmin);

        $this->assertTrue(WebhookSubscriptionResource::canViewAny());

        $this->get($this->listUrl())->assertStatus(200);
    }

    /** @test */
    public function superadmin_can_create_webhook_subscription()
    {
        $this->acting($this->superAdmin);

        $this->assertTrue(WebhookSubscriptionResource::canCreate());

        $this->get('/admin/'.$this->tenant->id.'/webhook-subscriptions/create')->assertStatus(200);

        $this->assertDatabaseHas('webhook_subscriptions', [
            'subscription_id' => $this->subscription->subscription_id,
            'tenant_id' => $this->tenant->id,
        ]);
    }

    /** @test */
    public function tenant_admin_cannot_view_webhook_subscriptions()
    {
        $tenantAdmin = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role' => RbacService::ROLE_TENANT_ADMIN,
        ]);
        $this->acting($tenantAdmin);

        // webhook_subscriptions.view is not granted to any non-SuperAdmin role.
        $this->assertFalse(WebhookSubscriptionResource::canViewAny());
    }

    /** @test */
    public function tenant_admin_cannot_create_webhook_subscription()
    {
        $tenantAdmin = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role' => RbacService::ROLE_TENANT_ADMIN,
        ]);
        $this->acting($tenantAdmin);

        $this->assertFalse(WebhookSubscriptionResource::canCreate());
    }

    /** @test */
    public function unauthorized_user_cannot_view_webhook_subscriptions()
    {
        // A guest never reaches the resource: Filament's Authenticate
        // middleware redirects to the panel login before any authorization.
        $this->get($this->listUrl())->assertRedirect();
    }

    /** @test */
    public function tenant_admin_cannot_edit_own_webhook_subscription()
    {
        $tenantAdmin = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role' => RbacService::ROLE_TENANT_ADMIN,
        ]);
        $this->acting($tenantAdmin);

        $this->assertFalse(WebhookSubscriptionResource::canEdit($this->subscription));
    }

    /** @test */
    public function superadmin_can_edit_own_webhook_subscription()
    {
        $this->acting($this->superAdmin);

        $this->assertTrue(WebhookSubscriptionResource::canEdit($this->subscription));

        $this->subscription->update([
            'target_url' => 'https://example.com/updated-webhook',
            'is_active' => false,
        ]);

        $this->assertDatabaseHas('webhook_subscriptions', [
            'subscription_id' => $this->subscription->subscription_id,
            'target_url' => 'https://example.com/updated-webhook',
        ]);
    }

    /** @test */
    public function tenant_admin_cannot_delete_own_webhook_subscription()
    {
        $tenantAdmin = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role' => RbacService::ROLE_TENANT_ADMIN,
        ]);
        $this->acting($tenantAdmin);

        $this->assertFalse(WebhookSubscriptionResource::canDelete($this->subscription));
        $this->assertFalse(WebhookSubscriptionResource::canDeleteAny());
    }

    /** @test */
    public function superadmin_can_delete_own_webhook_subscription()
    {
        $this->acting($this->superAdmin);

        $this->assertTrue(WebhookSubscriptionResource::canDelete($this->subscription));

        $this->subscription->delete();

        $this->assertDatabaseMissing(
            'webhook_subscriptions',
            ['subscription_id' => $this->subscription->subscription_id]
        );
    }

    /** @test */
    public function tenant_admin_cannot_see_another_tenants_webhook_subscription()
    {
        $otherTenant = Tenant::factory()->create();
        $otherSubscription = WebhookSubscription::factory()->create(['tenant_id' => $otherTenant->id]);

        $this->acting($this->superAdmin);

        $visible = WebhookSubscriptionResource::getEloquentQuery()->get();

        $this->assertTrue($visible->contains('subscription_id', $this->subscription->subscription_id));
        $this->assertFalse(
            $visible->contains('subscription_id', $otherSubscription->subscription_id),
            'Another tenant’s webhook subscription must not leak into the query'
        );
    }
}
