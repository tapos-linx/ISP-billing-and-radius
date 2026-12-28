<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\SubscriptionResource;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Subscription (Subscriber) Filament resource authorization & tenant isolation.
 *
 * The admin panel is tenant-scoped: every resource page lives under
 * /admin/{tenant}/{slug} (see AdminPanelProvider::tenant()). The list page is a
 * plain GET route and can be asserted directly; create/edit/delete go through
 * Livewire actions, so their authorization boundary is asserted through the
 * resource API the panel itself calls (SubscriptionResource::canCreate(),
 * ::canEdit(), ::canDelete()) — the same production code path — together with
 * the tenant-scoped Eloquent query the resource table runs.
 */
class SubscriptionResourceTest extends TestCase
{
    use DatabaseTransactions;

    private TenantContext $tenantContext;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantContext = app(TenantContext::class);
        $this->tenantContext->reset();

        $this->tenant = Tenant::factory()->create();
        $this->user = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role' => RbacService::ROLE_TENANT_ADMIN,
        ]);
        $this->subscriber = Subscriber::factory()->create(['tenant_id' => $this->tenant->id]);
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
        return '/admin/'.$this->tenant->id.'/subscriptions';
    }

    #[Test]
    public function tenant_can_view_subscribers()
    {
        $this->acting($this->user);

        $this->assertTrue(SubscriptionResource::canViewAny(), 'TenantAdmin can view subscribers');

        $this->get($this->listUrl())->assertStatus(200);
    }

    #[Test]
    public function tenant_can_create_subscriber()
    {
        $this->acting($this->user);

        $this->assertTrue(SubscriptionResource::canCreate(), 'TenantAdmin can create subscribers');

        // The create page is reachable and the tenant-scoped model write that
        // backs its create action succeeds.
        $this->get('/admin/'.$this->tenant->id.'/subscriptions/create')->assertStatus(200);

        $subscriber = Subscriber::create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'username' => 'testuser',
            'status' => 'active',
        ]);

        $this->assertSame($this->tenant->id, $subscriber->tenant_id);
        PostgresTenantGuc::set((int) $this->tenant->id);
        $this->assertDatabaseHas('subscribers', [
            'username' => 'testuser',
            'tenant_id' => $this->tenant->id,
        ]);
    }

    #[Test]
    public function unauthorized_user_cannot_view_subscribers()
    {
        // A guest never reaches the resource: Filament's Authenticate
        // middleware redirects to the panel login before any authorization.
        $this->get($this->listUrl())->assertRedirect();
    }

    #[Test]
    public function tenant_cannot_see_another_tenants_subscriber()
    {
        $otherTenant = Tenant::factory()->create();
        $otherSubscriber = Subscriber::factory()->create(['tenant_id' => $otherTenant->id]);

        $this->acting($this->user);

        $visible = SubscriptionResource::getEloquentQuery()->get();

        $this->assertTrue(
            $visible->contains('subscriber_id', $this->subscriber->subscriber_id),
            'TenantAdmin must see their own subscriber'
        );
        $this->assertFalse(
            $visible->contains('subscriber_id', $otherSubscriber->subscriber_id),
            'TenantAdmin must not see another tenant’s subscriber'
        );
    }

    #[Test]
    public function tenant_can_edit_own_subscriber()
    {
        $this->acting($this->user);

        $this->assertTrue(SubscriptionResource::canEdit($this->subscriber));

        $this->subscriber->update(['username' => 'updateduser', 'status' => 'suspended']);

        $this->assertDatabaseHas('subscribers', [
            'subscriber_id' => $this->subscriber->subscriber_id,
            'username' => 'updateduser',
            'status' => 'suspended',
        ]);
    }

    #[Test]
    public function unauthorized_user_cannot_edit_subscriber()
    {
        // BillingClerk holds no subscribers.update permission.
        $clerk = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role' => RbacService::ROLE_BILLING_CLERK,
        ]);
        $this->acting($clerk);

        $this->assertFalse(SubscriptionResource::canEdit($this->subscriber));
    }

    #[Test]
    public function tenant_can_delete_own_subscriber()
    {
        $this->acting($this->user);

        $this->assertTrue(SubscriptionResource::canDelete($this->subscriber));

        $this->subscriber->delete();

        $this->assertDatabaseMissing('subscribers', ['subscriber_id' => $this->subscriber->subscriber_id]);
    }

    #[Test]
    public function unauthorized_user_cannot_delete_subscriber()
    {
        $clerk = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role' => RbacService::ROLE_BILLING_CLERK,
        ]);
        $this->acting($clerk);

        $this->assertFalse(SubscriptionResource::canDelete($this->subscriber));
        $this->assertFalse(SubscriptionResource::canDeleteAny());
    }
}
