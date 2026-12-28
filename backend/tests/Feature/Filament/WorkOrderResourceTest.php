<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\WorkOrderResource;
use App\Models\FieldTechnician;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\FieldOps\FieldWorkforceService;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Verifies WorkOrderResource routing, tenant-scoped queries, fail-closed
 * WorkOrderPolicy authorization, and FieldWorkforceService status transitions.
 */
class WorkOrderResourceTest extends TestCase
{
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

    private function makeUser(string $role, ?int $tenantId): User
    {
        $user = new User;
        $user->forceFill([
            'id' => random_int(100000, 999999),
            'name' => "{$role} User",
            'email' => Str::lower($role).'.'.Str::random(6).'@example.isp',
            'role' => $role,
            'tenant_id' => $tenantId,
            'status' => 'active',
        ]);

        return $user;
    }

    private function ensureTenant(int $preferredId, string $slugSuffix): Tenant
    {
        $existing = Tenant::query()->find($preferredId);
        if ($existing instanceof Tenant) {
            return $existing;
        }

        /** @var Tenant $tenant */
        $tenant = Tenant::query()->create([
            'name' => "WO Test Tenant {$slugSuffix}",
            'slug' => "wo-test-{$slugSuffix}-".Str::lower(Str::random(5)),
        ]);

        return $tenant;
    }

    public function test_work_order_resource_routes_resolve(): void
    {
        $this->assertTrue(Route::has('filament.admin.resources.work-orders.index'));
        $this->assertTrue(Route::has('filament.admin.resources.work-orders.create'));
        $this->assertTrue(Route::has('filament.admin.resources.work-orders.edit'));

        $tenant = Tenant::query()->firstOrFail();
        $this->assertStringContainsString('/work-orders', WorkOrderResource::getUrl('index', ['tenant' => $tenant]));
        $this->assertStringContainsString('/work-orders/create', WorkOrderResource::getUrl('create', ['tenant' => $tenant]));
    }

    public function test_work_order_lifecycle_and_technician_release(): void
    {
        $tenant = $this->ensureTenant(1, 't1');
        $service = app(FieldWorkforceService::class);

        $tech = $service->registerTechnician((int) $tenant->id, [
            'name' => 'Tech Alpha',
            'phone' => '01700000001',
            'zone' => 'Dhaka-North',
        ]);

        $order = $service->createWorkOrder((int) $tenant->id, [
            'type' => 'install',
            'priority' => 'high',
            'address' => 'House 12, Road 4, Banani',
        ]);

        $this->assertSame('pending', $order->status);
        $this->assertSame('available', $tech->status);

        // Assign -> technician becomes on_job
        app(TenantContext::class)->setTenantId((int) $tenant->id);
        $assigned = $service->assignWorkOrder((string) $order->order_id, (string) $tech->technician_id);
        $this->assertNotNull($assigned);
        $this->assertSame('assigned', $assigned->status);
        $this->assertSame($tech->technician_id, $assigned->technician_id);

        /** @var FieldTechnician $freshTech */
        $freshTech = FieldTechnician::withoutGlobalScopes()->findOrFail($tech->technician_id);
        $this->assertSame('on_job', $freshTech->status);

        // Start -> in_progress
        $assigned->update(['status' => 'in_progress']);
        $this->assertSame('in_progress', $assigned->fresh()?->status);

        // Complete -> signature stored & technician released back to available
        $completed = $service->completeWorkOrder((string) $order->order_id, 'sig_sub_01', 'Fiber spliced OK');
        $this->assertNotNull($completed);
        $this->assertSame('completed', $completed->status);
        $this->assertSame('sig_sub_01', $completed->customer_signature);
        $this->assertNotNull($completed->completed_at);

        $freshTech->refresh();
        $this->assertSame('available', $freshTech->status);
    }

    public function test_work_order_policy_enforces_roles_cross_tenant_and_null_tenant_fail_closed(): void
    {
        $superAdmin = $this->makeUser(RbacService::ROLE_SUPER_ADMIN, null);
        $tenant1Admin = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, 1);
        $tenant2Admin = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, 2);
        $noc1 = $this->makeUser(RbacService::ROLE_NOC_ENGINEER, 1);
        $auditor1 = $this->makeUser(RbacService::ROLE_BILLING_AUDITOR, 1);
        $reseller1 = $this->makeUser(RbacService::ROLE_RESELLER_AGENT, 1);
        $nullAdmin = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, null);

        $order1 = (new WorkOrder)->forceFill(['order_id' => (string) Str::uuid(), 'tenant_id' => 1, 'status' => 'pending']);
        $orderNull = (new WorkOrder)->forceFill(['order_id' => (string) Str::uuid(), 'tenant_id' => null, 'status' => 'pending']);

        // SuperAdmin full access
        $this->assertTrue(Gate::forUser($superAdmin)->allows('view', $order1));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('create', WorkOrder::class));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('update', $order1));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('delete', $order1));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('deleteAny', WorkOrder::class));

        // Same-tenant TenantAdmin & NocEngineer can view/create/update, cannot delete
        foreach ([$tenant1Admin, $noc1] as $actor) {
            $this->assertTrue(Gate::forUser($actor)->allows('viewAny', WorkOrder::class));
            $this->assertTrue(Gate::forUser($actor)->allows('view', $order1));
            $this->assertTrue(Gate::forUser($actor)->allows('create', WorkOrder::class));
            $this->assertTrue(Gate::forUser($actor)->allows('update', $order1));
            $this->assertFalse(Gate::forUser($actor)->allows('delete', $order1));
            $this->assertFalse(Gate::forUser($actor)->allows('deleteAny', WorkOrder::class));
        }

        // BillingAuditor read-only within same tenant
        $this->assertTrue(Gate::forUser($auditor1)->allows('view', $order1));
        $this->assertFalse(Gate::forUser($auditor1)->allows('create', WorkOrder::class));
        $this->assertFalse(Gate::forUser($auditor1)->allows('update', $order1));

        // ResellerAgent denied
        $this->assertFalse(Gate::forUser($reseller1)->allows('viewAny', WorkOrder::class));
        $this->assertFalse(Gate::forUser($reseller1)->allows('view', $order1));

        // Cross-tenant & null-tenant fail closed
        $this->assertFalse(Gate::forUser($tenant2Admin)->allows('view', $order1));
        $this->assertFalse(Gate::forUser($tenant2Admin)->allows('update', $order1));
        $this->assertFalse(Gate::forUser($nullAdmin)->allows('view', $order1));
        $this->assertFalse(Gate::forUser($tenant1Admin)->allows('view', $orderNull));
        $this->assertFalse(Gate::forUser($tenant1Admin)->allows('update', $orderNull));
    }

    public function test_work_order_resource_eloquent_query_is_strictly_tenant_scoped(): void
    {
        $tenant1 = $this->ensureTenant(1, 'q1');
        $tenant2 = $this->ensureTenant(2, 'q2');
        $service = app(FieldWorkforceService::class);

        $order1 = $service->createWorkOrder((int) $tenant1->id, ['address' => 'Tenant 1 Site']);
        $order2 = $service->createWorkOrder((int) $tenant2->id, ['address' => 'Tenant 2 Site']);

        $admin1 = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, (int) $tenant1->id);
        $this->actingAs($admin1);
        app(TenantContext::class)->setTenantId((int) $tenant1->id);
        app(TenantContext::class)->setSuperAdmin(false);

        $ids = WorkOrderResource::getEloquentQuery()->pluck('order_id')->all();
        $this->assertContains($order1->order_id, $ids);
        $this->assertNotContains($order2->order_id, $ids);

        // Null-tenant user gets zero rows (fail-closed)
        $nullAdmin = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, null);
        $this->actingAs($nullAdmin);
        $this->assertSame([], WorkOrderResource::getEloquentQuery()->pluck('order_id')->all());
    }
}
