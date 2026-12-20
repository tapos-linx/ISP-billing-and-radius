<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\OltResource;
use App\Models\Olt;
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
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * P0-14: Olt resource tenant isolation & authorization.
 *
 * Asserts the Laravel policies (wired to RbacService) are consulted
 * server-side by the Olt Filament resource,
 * not merely hidden by UI confirmation dialogs.
 */
class OltResourceTest extends TestCase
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
            ['email' => 'superadmin.p14.olt@example.isp'],
            [
                'name' => 'Super Admin P0-14 Olt',
                'password' => bcrypt('SuperAdmin@2026!'),
                'email_verified_at' => now(),
                'tenant_id' => 1,
                'role' => RbacService::ROLE_SUPER_ADMIN,
                'status' => 'active',
            ]
        );
    }

    private function tenantAdmin(): User
    {
        return User::firstOrCreate(
            ['email' => 'tenantadmin.p14.olt@example.isp'],
            [
                'name' => 'Tenant Admin P0-14 Olt',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => 2,
                'role' => RbacService::ROLE_TENANT_ADMIN,
                'status' => 'active',
            ]
        );
    }

    private function reseller(): User
    {
        return User::firstOrCreate(
            ['email' => 'reseller.p14.olt@example.isp'],
            [
                'name' => 'Reseller Agent P0-14 Olt',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => 3,
                'role' => RbacService::ROLE_RESELLER_AGENT,
                'status' => 'active',
            ]
        );
    }

    private function oltFixture(int $tenantId): Olt
    {
        $olt = Olt::withoutGlobalScopes()->where('tenant_id', $tenantId)->first();

        if ($olt === null) {
            $olt = Olt::withoutGlobalScopes()->create([
                'olt_id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'name' => 'OLT '.$tenantId,
                'vendor' => 'huawei',
                'ip_address' => '10.10.'.$tenantId.'.1',
                'management_port' => 161,
                'status' => 'active',
            ]);
        }

        return $olt;
    }

    #[Test]
    public function policies_are_registered_and_consulted_via_gate(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();
        $reseller = $this->reseller();

        $this->acting($superAdmin);
        $this->assertTrue(Gate::allows('viewAny', Olt::class), 'SuperAdmin can viewAny Olt');
        $this->assertTrue(Gate::allows('create', Olt::class), 'SuperAdmin can create Olt');

        $this->acting($tenantAdmin);
        $this->assertFalse(Gate::allows('create', Olt::class), 'TenantAdmin cannot create Olt');
        $this->assertFalse(Gate::allows('viewAny', Olt::class), 'TenantAdmin cannot viewAny Olt');

        $this->acting($reseller);
        $this->assertFalse(Gate::allows('create', Olt::class), 'Reseller cannot create Olt');
        $this->assertFalse(Gate::allows('viewAny', Olt::class), 'Reseller cannot viewAny Olt');
    }

    #[Test]
    public function olt_resource_restricted_to_superadmin(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();
        $reseller = $this->reseller();
        $olt = $this->oltFixture(1);

        $this->acting($superAdmin);
        $this->assertTrue(OltResource::canViewAny(), 'SuperAdmin can viewAny');
        $this->assertTrue(OltResource::canCreate(), 'SuperAdmin can create');
        $this->assertTrue(OltResource::canEdit($olt), 'SuperAdmin can edit');
        $this->assertTrue(OltResource::canDelete($olt), 'SuperAdmin can delete');
        $this->assertTrue(OltResource::canDeleteAny(), 'SuperAdmin can deleteAny');

        $this->acting($tenantAdmin);
        $this->assertFalse(OltResource::canViewAny(), 'TenantAdmin OltResource viewAny must be SuperAdmin-only');
        $this->assertFalse(OltResource::canCreate(), 'TenantAdmin OltResource create must be SuperAdmin-only');
        $this->assertFalse(OltResource::canEdit($olt), 'TenantAdmin OltResource edit must be SuperAdmin-only');
        $this->assertFalse(OltResource::canDelete($olt), 'TenantAdmin OltResource delete must be SuperAdmin-only');
        $this->assertFalse(OltResource::canDeleteAny(), 'TenantAdmin OltResource deleteAny must be SuperAdmin-only');

        $this->acting($reseller);
        $this->assertFalse(OltResource::canViewAny(), 'Reseller OltResource viewAny must be SuperAdmin-only');
        $this->assertFalse(OltResource::canCreate(), 'Reseller OltResource create must be SuperAdmin-only');
        $this->assertFalse(OltResource::canEdit($olt), 'Reseller OltResource edit must be SuperAdmin-only');
        $this->assertFalse(OltResource::canDelete($olt), 'Reseller OltResource delete must be SuperAdmin-only');
        $this->assertFalse(OltResource::canDeleteAny(), 'Reseller OltResource deleteAny must be SuperAdmin-only');
    }

    #[Test]
    public function cross_tenant_olt_access_blocked(): void
    {
        $tenantAdmin = $this->tenantAdmin(); // tenant_id 2
        $olt = $this->oltFixture(3); // Different tenant

        $this->acting($tenantAdmin);
        $this->assertFalse(Gate::allows('view', $olt), 'Cross-tenant Olt view must be blocked');
        $this->assertFalse(Gate::allows('create', Olt::class), 'Cross-tenant create must be blocked');
    }

    #[Test]
    public function resource_structure_is_valid(): void
    {
        // Basic structural test - full form testing requires Filament test infrastructure
        $this->assertTrue(class_exists(OltResource::class));
        $this->assertTrue(method_exists(OltResource::class, 'form'));
        $this->assertTrue(method_exists(OltResource::class, 'table'));
        $this->assertTrue(method_exists(OltResource::class, 'getPages'));
    }

    #[Test]
    public function sensitive_fields_use_password_masking(): void
    {
        $livewire = new class extends Component implements HasForms
        {
            use InteractsWithForms;
        };

        $form = OltResource::form(Form::make($livewire));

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

    #[Test]
    public function sensitive_fields_never_exposed_in_table_columns(): void
    {
        $livewire = new class extends Component implements HasForms, HasTable
        {
            use InteractsWithForms;
            use InteractsWithTable;
        };

        $table = OltResource::table(Table::make($livewire));

        $columnNames = array_keys($table->getColumns());

        $this->assertNotContains('snmp_community', $columnNames, 'snmp_community must not appear in table columns');
        $this->assertNotContains('auth_secret', $columnNames, 'auth_secret must not appear in table columns');
    }
}
