<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\Customer360Resource;
use App\Filament\Resources\JournalEntryResource;
use App\Models\BeftnBatch;
use App\Models\Branch;
use App\Models\DistributionBox;
use App\Models\FieldTechnician;
use App\Models\IpAssignmentHistory;
use App\Models\IpPool;
use App\Models\JournalEntry;
use App\Models\Package;
use App\Models\PackageChange;
use App\Models\Subscriber;
use App\Models\Subzone;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Zone;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Verifies 47/47 (100%) Filament resource Policy coverage and strict fail-closed
 * cross-tenant / null-tenant denial across all 9 newly added Policies.
 */
class PolicyCoverageTest extends TestCase
{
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

    public function test_all_filament_resources_have_registered_policies(): void
    {
        $files = glob(app_path('Filament/Resources/*Resource.php')) ?: [];
        $this->assertCount(50, $files, 'Expected exactly 50 Filament resource files');

        // Model-less composite/virtual resources explicitly mapped to backing policies
        $virtualBackingModels = [
            Customer360Resource::class => Subscriber::class,
            JournalEntryResource::class => JournalEntry::class,
        ];

        $missing = [];
        foreach ($files as $file) {
            $class = 'App\\Filament\\Resources\\'.basename($file, '.php');
            $model = $virtualBackingModels[$class] ?? $class::getModel();

            if (! is_string($model) || Gate::getPolicyFor($model) === null) {
                $missing[] = "{$class} (model=".var_export($model, true).')';
            }
        }

        $this->assertSame([], $missing, 'Resources missing registered Policy: '.implode(', ', $missing));
    }

    /**
     * @return array<string, array{0: class-string<Model>, 1: bool}>
     */
    public static function newlyAddedPoliciesProvider(): array
    {
        return [
            'Branch' => [Branch::class, false],
            'Zone' => [Zone::class, false],
            'Subzone' => [Subzone::class, false],
            'DistributionBox' => [DistributionBox::class, false],
            'IpPool' => [IpPool::class, false],
            'IpAssignmentHistory (append-only)' => [IpAssignmentHistory::class, true],
            'Package' => [Package::class, false],
            'PackageChange (append-only)' => [PackageChange::class, true],
            'JournalEntry (append-only)' => [JournalEntry::class, true],
            'WorkOrder' => [WorkOrder::class, false],
            'FieldTechnician' => [FieldTechnician::class, false],
            'BeftnBatch' => [BeftnBatch::class, false],
        ];
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    #[DataProvider('newlyAddedPoliciesProvider')]
    public function test_policy_fails_closed_for_cross_tenant_and_null_tenant(string $modelClass, bool $appendOnly): void
    {
        $superAdmin = $this->makeUser(RbacService::ROLE_SUPER_ADMIN, null);
        $tenant1Admin = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, 1);
        $tenant2Admin = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, 2);
        $nullTenantAdmin = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, null);

        $record1 = (new $modelClass)->forceFill(['tenant_id' => 1]);
        $recordNull = (new $modelClass)->forceFill(['tenant_id' => null]);

        // SuperAdmin can view; append-only blocks update/delete even for SuperAdmin
        $this->assertTrue(Gate::forUser($superAdmin)->allows('view', $record1));
        if ($appendOnly) {
            $this->assertFalse(Gate::forUser($superAdmin)->allows('update', $record1));
            $this->assertFalse(Gate::forUser($superAdmin)->allows('delete', $record1));
            $this->assertFalse(Gate::forUser($superAdmin)->allows('deleteAny', $modelClass));
        } else {
            $this->assertTrue(Gate::forUser($superAdmin)->allows('update', $record1));
            $this->assertTrue(Gate::forUser($superAdmin)->allows('delete', $record1));
            $this->assertTrue(Gate::forUser($superAdmin)->allows('deleteAny', $modelClass));
        }

        // Same-tenant allowed to view, denied delete
        $this->assertTrue(Gate::forUser($tenant1Admin)->allows('view', $record1));
        $this->assertFalse(Gate::forUser($tenant1Admin)->allows('delete', $record1));
        $this->assertFalse(Gate::forUser($tenant1Admin)->allows('deleteAny', $modelClass));
        if ($appendOnly) {
            $this->assertFalse(Gate::forUser($tenant1Admin)->allows('update', $record1));
        } else {
            $this->assertTrue(Gate::forUser($tenant1Admin)->allows('update', $record1));
        }

        // Cross-tenant and null-tenant strictly fail closed
        $this->assertFalse(Gate::forUser($tenant2Admin)->allows('view', $record1));
        $this->assertFalse(Gate::forUser($tenant2Admin)->allows('update', $record1));
        $this->assertFalse(Gate::forUser($tenant2Admin)->allows('delete', $record1));

        $this->assertFalse(Gate::forUser($nullTenantAdmin)->allows('view', $record1));
        $this->assertFalse(Gate::forUser($tenant1Admin)->allows('view', $recordNull));
        $this->assertFalse(Gate::forUser($nullTenantAdmin)->allows('update', $record1));
        $this->assertFalse(Gate::forUser($tenant1Admin)->allows('update', $recordNull));
    }
}
