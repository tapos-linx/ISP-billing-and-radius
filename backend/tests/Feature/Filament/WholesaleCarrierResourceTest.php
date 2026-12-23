<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\WholesaleCarrierResource;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WholesaleCarrier;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * WholesaleCarrier Filament resource authorization & tenant isolation.
 *
 * The admin panel is tenant-scoped: every resource page lives under
 * /admin/{tenant}/{slug} (see AdminPanelProvider::tenant()). The list page is a
 * plain GET route and can be asserted directly; create/edit/delete go through
 * Livewire actions, so their authorization boundary is asserted through the
 * resource API the panel itself calls (WholesaleCarrierResource::canCreate(),
 * ::canEdit(), ::canDelete()) — the same production code path — together with
 * the tenant-scoped Eloquent query the resource table runs.
 */
class WholesaleCarrierResourceTest extends TestCase
{
    private Tenant $tenant;

    private User $superAdmin;

    private WholesaleCarrier $carrier;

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
        $this->carrier = WholesaleCarrier::factory()->create([
            'tenant_id' => $this->tenant->id,
            'carrier_name' => 'Test Carrier',
            'carrier_code' => 'TC001',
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
        return '/admin/'.$this->tenant->id.'/wholesale-carriers';
    }

    #[Test]
    public function superadmin_can_view_wholesale_carriers(): void
    {
        $this->acting($this->superAdmin);

        $this->assertTrue(WholesaleCarrierResource::canViewAny());

        $this->get($this->listUrl())->assertStatus(200);
    }

    #[Test]
    public function superadmin_can_create_wholesale_carrier(): void
    {
        $this->acting($this->superAdmin);

        $this->assertTrue(WholesaleCarrierResource::canCreate());

        $this->get('/admin/'.$this->tenant->id.'/wholesale-carriers/create')->assertStatus(200);
    }

    #[Test]
    public function tenant_admin_cannot_view_wholesale_carriers(): void
    {
        $tenantAdmin = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role' => RbacService::ROLE_TENANT_ADMIN,
        ]);
        $this->acting($tenantAdmin);

        // wholesale_carriers.view is not granted to any non-SuperAdmin role.
        $this->assertFalse(WholesaleCarrierResource::canViewAny());
    }

    #[Test]
    public function tenant_admin_cannot_create_wholesale_carrier(): void
    {
        $tenantAdmin = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role' => RbacService::ROLE_TENANT_ADMIN,
        ]);
        $this->acting($tenantAdmin);

        $this->assertFalse(WholesaleCarrierResource::canCreate());
    }

    #[Test]
    public function unauthorized_user_cannot_view_wholesale_carriers(): void
    {
        // A guest never reaches the resource: Filament's Authenticate
        // middleware redirects to the panel login before any authorization.
        $this->get($this->listUrl())->assertRedirect();
    }

    #[Test]
    public function tenant_admin_cannot_edit_own_wholesale_carrier(): void
    {
        $tenantAdmin = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role' => RbacService::ROLE_TENANT_ADMIN,
        ]);
        $this->acting($tenantAdmin);

        $this->assertFalse(WholesaleCarrierResource::canEdit($this->carrier));
    }

    #[Test]
    public function superadmin_can_edit_own_wholesale_carrier(): void
    {
        $this->acting($this->superAdmin);

        $this->assertTrue(WholesaleCarrierResource::canEdit($this->carrier));

        $this->carrier->update([
            'carrier_name' => 'Updated Carrier',
            'carrier_code' => 'UC001',
        ]);

        $this->assertDatabaseHas('wholesale_carriers', [
            'carrier_id' => $this->carrier->carrier_id,
            'carrier_name' => 'Updated Carrier',
            'carrier_code' => 'UC001',
        ]);
    }

    #[Test]
    public function tenant_admin_cannot_delete_own_wholesale_carrier(): void
    {
        $tenantAdmin = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role' => RbacService::ROLE_TENANT_ADMIN,
        ]);
        $this->acting($tenantAdmin);

        $this->assertFalse(WholesaleCarrierResource::canDelete($this->carrier));
        $this->assertFalse(WholesaleCarrierResource::canDeleteAny());
    }

    #[Test]
    public function superadmin_can_delete_own_wholesale_carrier(): void
    {
        $this->acting($this->superAdmin);

        $this->assertTrue(WholesaleCarrierResource::canDelete($this->carrier));

        $this->carrier->delete();

        $this->assertDatabaseMissing(
            'wholesale_carriers',
            ['carrier_id' => $this->carrier->carrier_id]
        );
    }

    #[Test]
    public function superadmin_cannot_see_another_tenants_wholesale_carrier(): void
    {
        $otherTenant = Tenant::factory()->create();
        $otherCarrier = WholesaleCarrier::factory()->create(['tenant_id' => $otherTenant->id, 'carrier_name' => 'Other Carrier', 'carrier_code' => 'OC001']);

        $this->acting($this->superAdmin);

        $visible = WholesaleCarrierResource::getEloquentQuery()->get();

        $this->assertTrue($visible->contains('carrier_id', $this->carrier->carrier_id));
        $this->assertFalse(
            $visible->contains('carrier_id', $otherCarrier->carrier_id),
            'Another tenant’s wholesale carrier must not leak into the query'
        );
    }
}
