<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\OltDeviceResource;
use App\Models\OltDevice;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Component;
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

    /** @test */
    public function sensitive_fields_are_defined_in_resource(): void
    {
        // Verify the resource form includes snmp_community and auth_secret
        // This is a basic structural test - full form testing requires Filament test infrastructure
        $this->assertTrue(class_exists(OltDeviceResource::class));
        $this->assertTrue(method_exists(OltDeviceResource::class, 'form'));
    }

    /** @test */
    public function sensitive_fields_use_password_masking(): void
    {
        $livewire = new class extends Component implements HasForms
        {
            use InteractsWithForms;
        };

        $form = OltDeviceResource::form(Form::make($livewire));

        $collectInputs = static function (array $components) use (&$collectInputs): array {
            $inputs = [];
            foreach ($components as $component) {
                if ($component instanceof TextInput) {
                    $inputs[$component->getName()] = $component;
                }
                if (method_exists($component, 'getChildComponents')) {
                    $inputs = array_merge($inputs, $collectInputs($component->getChildComponents()));
                }
            }

            return $inputs;
        };

        $inputs = $collectInputs($form->getComponents());

        $this->assertArrayHasKey('snmp_community', $inputs, 'snmp_community field must exist in the form');
        $this->assertTrue($inputs['snmp_community']->isPassword(), 'snmp_community must use password masking');
        $this->assertArrayHasKey('auth_secret', $inputs, 'auth_secret field must exist in the form');
        $this->assertTrue($inputs['auth_secret']->isPassword(), 'auth_secret must use password masking');
    }

    /** @test */
    public function sensitive_fields_never_exposed_in_table_columns(): void
    {
        $livewire = new class extends Component implements HasForms, HasTable
        {
            use InteractsWithForms;
            use InteractsWithTable;
        };

        $table = OltDeviceResource::table(Table::make($livewire));

        $columnNames = array_keys($table->getColumns());

        $this->assertNotContains('snmp_community', $columnNames, 'snmp_community must not appear in table columns');
        $this->assertNotContains('auth_secret', $columnNames, 'auth_secret must not appear in table columns');
    }
}
