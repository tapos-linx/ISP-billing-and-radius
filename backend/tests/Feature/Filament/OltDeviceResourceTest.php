<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\OltDeviceResource;
use App\Models\OltDevice;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * P5-01: OltDevice resource tenant isolation & authorization.
 *
 * Asserts the Laravel policies (wired to RbacService) are consulted
 * server-side by the OltDevice Filament resource,
 * not merely hidden by UI confirmation dialogs.
 */
class OltDeviceResourceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
    }

    /** @test */
    public function policies_are_registered_and_consulted_via_gate(): void
    {
        $superAdmin = User::find(1);
        $reseller = User::find(2);

        $this->acting($superAdmin);
        $this->assertTrue(Gate::allows('viewAny', OltDevice::class), 'SuperAdmin can viewAny OltDevice');
        $this->assertTrue(Gate::allows('create', OltDevice::class), 'SuperAdmin can create OltDevice');

        $this->acting($reseller);
        $this->assertFalse(Gate::allows('create', OltDevice::class), 'Reseller cannot create OltDevice');
        $this->assertFalse(Gate::allows('viewAny', OltDevice::class), 'Reseller cannot viewAny OltDevice');
    }

    /** @test */
    public function olt_device_resource_restricted_to_superadmin(): void
    {
        $superAdmin = User::find(1);
        $reseller = User::find(2);
        $oltDevice = OltDevice::first();

        if (! $oltDevice) {
            $this->markTestSkipped('No OltDevice fixture present');
        }

        $this->acting($superAdmin);
        $this->assertTrue(OltDeviceResource::canViewAny(), 'SuperAdmin can viewAny');
        $this->assertTrue(OltDeviceResource::canCreate(), 'SuperAdmin can create');
        $this->assertTrue(OltDeviceResource::canEdit($oltDevice), 'SuperAdmin can edit');
        $this->assertTrue(OltDeviceResource::canDelete($oltDevice), 'SuperAdmin can delete');
        $this->assertTrue(OltDeviceResource::canDeleteAny(), 'SuperAdmin can deleteAny');

        $this->acting($reseller);
        $this->assertFalse(OltDeviceResource::canViewAny(), 'TenantResource viewAny must be SuperAdmin-only');
        $this->assertFalse(OltDeviceResource::canCreate(), 'TenantResource create must be SuperAdmin-only');
        $this->assertFalse(OltDeviceResource::canEdit($oltDevice), 'TenantResource edit must be SuperAdmin-only');
        $this->assertFalse(OltDeviceResource::canDelete($oltDevice), 'TenantResource delete must be SuperAdmin-only');
        $this->assertFalse(OltDeviceResource::canDeleteAny(), 'TenantResource deleteAny must be SuperAdmin-only');
    }

    /** @test */
    public function cross_tenant_olt_device_access_blocked(): void
    {
        $reseller = User::find(2); // tenant_id 2
        $oltDevice = OltDevice::withoutGlobalScopes()
            ->where('tenant_id', 3)
            ->first();

        if (! $oltDevice) {
            $this->markTestSkipped('No cross-tenant OltDevice fixture present');
        }

        $this->acting($reseller);
        $this->assertFalse(Gate::allows('view', $oltDevice), 'Cross-tenant OltDevice view must be blocked');
        $this->assertFalse(Gate::allows('create', OltDevice::class), 'Cross-tenant create must be blocked');
    }
}