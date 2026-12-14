<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\OltDeviceResource;
use App\Models\OltDevice;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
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

    private function acting($user): void
    {
        Auth::setUser($user);
    }

    private function superAdmin(): User
    {
        return User::firstOrCreate(
            ['email' => 'superadmin.p5.01@example.isp'],
            [
                'name' => 'Super Admin P5-01',
                'password' => bcrypt('SuperAdmin@2026!'),
                'email_verified_at' => now(),
                'tenant_id' => 1,
                'role' => RbacService::ROLE_SUPER_ADMIN,
                'status' => 'active',
            ]
        );
    }

    private function reseller(): User
    {
        return User::firstOrCreate(
            ['email' => 'reseller.p5.01@example.isp'],
            [
                'name' => 'Reseller Agent P5-01',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => 2,
                'role' => RbacService::ROLE_RESELLER_AGENT,
                'status' => 'active',
            ]
        );
    }

    private function oltDeviceFixture(int $tenantId): OltDevice
    {
        $device = OltDevice::withoutGlobalScopes()->where('tenant_id', $tenantId)->first();

        if ($device === null) {
            $device = OltDevice::withoutGlobalScopes()->create([
                'olt_device_id' => (string) Str::uuid(),
                'olt_id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'name' => 'OLT Device '.$tenantId,
                'vendor' => 'huawei',
                'ip_address' => '10.10.'.$tenantId.'.1',
                'status' => 'active',
            ]);
        }

        return $device;
    }

    /** @test */
    public function policies_are_registered_and_consulted_via_gate(): void
    {
        $superAdmin = $this->superAdmin();
        $reseller = $this->reseller();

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
        $superAdmin = $this->superAdmin();
        $reseller = $this->reseller();
        $oltDevice = $this->oltDeviceFixture(1);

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
        $reseller = $this->reseller(); // tenant_id 2
        $oltDevice = $this->oltDeviceFixture(3);

        $this->acting($reseller);
        $this->assertFalse(Gate::allows('view', $oltDevice), 'Cross-tenant OltDevice view must be blocked');
        $this->assertFalse(Gate::allows('create', OltDevice::class), 'Cross-tenant create must be blocked');
    }
}
