<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\FieldTechnicianResource;
use App\Models\FieldTechnician;
use App\Models\Tenant;
use App\Models\User;
use App\Services\FieldOps\FieldWorkforceService;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Verifies FieldTechnicianResource routing, tenant-scoped queries, fail-closed
 * FieldTechnicianPolicy authorization, and FieldWorkforceService lifecycle.
 */
class FieldTechnicianResourceTest extends TestCase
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
            'name' => "FT Test Tenant {$slugSuffix}",
            'slug' => "ft-test-{$slugSuffix}-".Str::lower(Str::random(5)),
        ]);

        return $tenant;
    }

    public function test_field_technician_resource_routes_resolve(): void
    {
        $this->assertTrue(Route::has('filament.admin.resources.field-technicians.index'));
        $this->assertTrue(Route::has('filament.admin.resources.field-technicians.create'));
        $this->assertTrue(Route::has('filament.admin.resources.field-technicians.edit'));

        $tenant = Tenant::query()->firstOrFail();
        $this->assertStringContainsString('/field-technicians', FieldTechnicianResource::getUrl('index', ['tenant' => $tenant]));
        $this->assertStringContainsString('/field-technicians/create', FieldTechnicianResource::getUrl('create', ['tenant' => $tenant]));
    }

    public function test_field_technician_crud_and_status_transitions(): void
    {
        $tenant = $this->ensureTenant(1, 't1');
        $service = app(FieldWorkforceService::class);

        $tech = $service->registerTechnician((int) $tenant->id, [
            'name' => 'Field Tech One',
            'phone' => '01700000099',
            'email' => 'tech.one@example.isp',
            'zone' => 'Gulshan-1',
        ]);

        $this->assertSame('available', $tech->status);
        $this->assertSame('Gulshan-1', $tech->zone);

        app(TenantContext::class)->setTenantId((int) $tenant->id);
        $updated = $service->updateGpsLocation((string) $tech->technician_id, 23.7925, 90.4078);
        $this->assertNotNull($updated);
        $this->assertEqualsWithDelta(23.7925, (float) $updated->current_lat, 0.0001);

        $available = $service->getAvailableTechniciansInZone((int) $tenant->id, 'Gulshan-1');
        $this->assertTrue($available->contains('technician_id', $tech->technician_id));

        // Transition to off_duty removes technician from available zone lookup
        $tech->update(['status' => 'off_duty']);
        $afterOffDuty = $service->getAvailableTechniciansInZone((int) $tenant->id, 'Gulshan-1');
        $this->assertFalse($afterOffDuty->contains('technician_id', $tech->technician_id));

        // Transition back to available restores lookup visibility
        $tech->update(['status' => 'available']);
        $restored = $service->getAvailableTechniciansInZone((int) $tenant->id, 'Gulshan-1');
        $this->assertTrue($restored->contains('technician_id', $tech->technician_id));
    }

    public function test_field_technician_policy_enforces_roles_cross_tenant_and_null_tenant_fail_closed(): void
    {
        $superAdmin = $this->makeUser(RbacService::ROLE_SUPER_ADMIN, null);
        $tenant1Admin = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, 1);
        $tenant2Admin = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, 2);
        $noc1 = $this->makeUser(RbacService::ROLE_NOC_ENGINEER, 1);
        $hr1 = $this->makeUser(RbacService::ROLE_HR_MANAGER, 1);
        $auditor1 = $this->makeUser(RbacService::ROLE_BILLING_AUDITOR, 1);
        $reseller1 = $this->makeUser(RbacService::ROLE_RESELLER_AGENT, 1);
        $nullAdmin = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, null);

        $tech1 = (new FieldTechnician)->forceFill(['technician_id' => (string) Str::uuid(), 'tenant_id' => 1, 'status' => 'available']);
        $techNull = (new FieldTechnician)->forceFill(['technician_id' => (string) Str::uuid(), 'tenant_id' => null, 'status' => 'available']);

        // SuperAdmin full access
        $this->assertTrue(Gate::forUser($superAdmin)->allows('view', $tech1));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('create', FieldTechnician::class));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('update', $tech1));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('delete', $tech1));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('deleteAny', FieldTechnician::class));

        // Same-tenant TenantAdmin, NocEngineer, HrManager can view/create/update, cannot delete
        foreach ([$tenant1Admin, $noc1, $hr1] as $actor) {
            $this->assertTrue(Gate::forUser($actor)->allows('viewAny', FieldTechnician::class));
            $this->assertTrue(Gate::forUser($actor)->allows('view', $tech1));
            $this->assertTrue(Gate::forUser($actor)->allows('create', FieldTechnician::class));
            $this->assertTrue(Gate::forUser($actor)->allows('update', $tech1));
            $this->assertFalse(Gate::forUser($actor)->allows('delete', $tech1));
            $this->assertFalse(Gate::forUser($actor)->allows('deleteAny', FieldTechnician::class));
        }

        // BillingAuditor view-only within same tenant
        $this->assertTrue(Gate::forUser($auditor1)->allows('view', $tech1));
        $this->assertFalse(Gate::forUser($auditor1)->allows('create', FieldTechnician::class));
        $this->assertFalse(Gate::forUser($auditor1)->allows('update', $tech1));

        // ResellerAgent denied
        $this->assertFalse(Gate::forUser($reseller1)->allows('viewAny', FieldTechnician::class));
        $this->assertFalse(Gate::forUser($reseller1)->allows('view', $tech1));

        // Cross-tenant & null-tenant fail closed
        $this->assertFalse(Gate::forUser($tenant2Admin)->allows('view', $tech1));
        $this->assertFalse(Gate::forUser($tenant2Admin)->allows('update', $tech1));
        $this->assertFalse(Gate::forUser($nullAdmin)->allows('view', $tech1));
        $this->assertFalse(Gate::forUser($tenant1Admin)->allows('view', $techNull));
        $this->assertFalse(Gate::forUser($tenant1Admin)->allows('update', $techNull));
    }

    public function test_field_technician_resource_eloquent_query_is_strictly_tenant_scoped(): void
    {
        $tenant1 = $this->ensureTenant(1, 'q1');
        $tenant2 = $this->ensureTenant(2, 'q2');
        $service = app(FieldWorkforceService::class);

        $tech1 = $service->registerTechnician((int) $tenant1->id, [
            'name' => 'Tenant 1 Tech',
            'phone' => '01711111111',
            'zone' => 'Zone-A',
        ]);
        $tech2 = $service->registerTechnician((int) $tenant2->id, [
            'name' => 'Tenant 2 Tech',
            'phone' => '01722222222',
            'zone' => 'Zone-B',
        ]);

        $admin1 = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, (int) $tenant1->id);
        $this->actingAs($admin1);
        app(TenantContext::class)->setTenantId((int) $tenant1->id);
        app(TenantContext::class)->setSuperAdmin(false);

        $ids = FieldTechnicianResource::getEloquentQuery()->pluck('technician_id')->all();
        $this->assertContains($tech1->technician_id, $ids);
        $this->assertNotContains($tech2->technician_id, $ids);

        // Null-tenant user gets zero rows (fail-closed)
        $nullAdmin = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, null);
        $this->actingAs($nullAdmin);
        $this->assertSame([], FieldTechnicianResource::getEloquentQuery()->pluck('technician_id')->all());
    }
}
