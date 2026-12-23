<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\BankReconciliation\BankReconciliationPage;
use App\Filament\BankReconciliation\Pages\ImportBankStatementPage;
use App\Filament\Pages\NocCommandCenter;
use App\Filament\Resources\IpamDashboard\IpamDashboard;
use App\Filament\Resources\IpamDashboard\Pages\IndexPage;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Verifies 100% fail-closed canAccess() authorization across all custom
 * Filament Pages (including auto-discovery under app/Filament/).
 */
class FilamentPageAccessTest extends TestCase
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

    public function test_all_custom_filament_pages_override_can_access_and_fail_closed(): void
    {
        $customPages = [
            NocCommandCenter::class,
            BankReconciliationPage::class,
            ImportBankStatementPage::class,
            IpamDashboard::class,
            IndexPage::class,
        ];

        // Auto-discover any files in app/Filament/Pages and app/Filament/BankReconciliation
        $discoveredFiles = array_merge(
            glob(app_path('Filament/Pages/*.php')) ?: [],
            glob(app_path('Filament/BankReconciliation/*.php')) ?: [],
            glob(app_path('Filament/BankReconciliation/Pages/*.php')) ?: [],
            glob(app_path('Filament/Resources/IpamDashboard/*.php')) ?: [],
            glob(app_path('Filament/Resources/IpamDashboard/Pages/*.php')) ?: [],
        );

        foreach ($discoveredFiles as $file) {
            $relative = str_replace([app_path().DIRECTORY_SEPARATOR, '.php'], '', $file);
            $fqcn = 'App\\'.str_replace(DIRECTORY_SEPARATOR, '\\', $relative);
            if (class_exists($fqcn) && ! in_array($fqcn, $customPages, true)) {
                $customPages[] = $fqcn;
            }
        }

        $this->assertNotEmpty($customPages);

        // Unauthenticated fails closed on every single custom page
        auth()->logout();
        foreach ($customPages as $pageClass) {
            $method = new ReflectionMethod($pageClass, 'canAccess');
            $this->assertSame(
                $pageClass,
                $method->getDeclaringClass()->getName(),
                "{$pageClass} must explicitly override canAccess()"
            );
            $this->assertFalse($pageClass::canAccess(), "{$pageClass} must deny unauthenticated users");
        }

        // ResellerAgent and null-tenant TenantAdmin fail closed on every single custom page
        $this->actingAs($this->makeUser(RbacService::ROLE_RESELLER_AGENT, 1));
        foreach ($customPages as $pageClass) {
            $this->assertFalse($pageClass::canAccess(), "{$pageClass} must deny ResellerAgent");
        }

        $this->actingAs($this->makeUser(RbacService::ROLE_TENANT_ADMIN, null));
        foreach ($customPages as $pageClass) {
            $this->assertFalse($pageClass::canAccess(), "{$pageClass} must deny null-tenant TenantAdmin");
        }
    }

    public function test_noc_and_ipam_pages_enforce_exact_role_matrix(): void
    {
        $targets = [
            NocCommandCenter::class,
            IpamDashboard::class,
            IndexPage::class,
        ];

        $allowed = [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_TENANT_ADMIN,
            RbacService::ROLE_NOC_ENGINEER,
        ];

        $denied = [
            RbacService::ROLE_BILLING_CLERK,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_HR_MANAGER,
            RbacService::ROLE_RESELLER_AGENT,
        ];

        foreach ($targets as $target) {
            auth()->logout();
            $this->assertFalse($target::canAccess(), "{$target} must deny guests");

            foreach ($allowed as $role) {
                $this->actingAs($this->makeUser($role, 1));
                $this->assertTrue($target::canAccess(), "{$target} should allow {$role} with tenant_id=1");
            }

            foreach ($denied as $role) {
                $this->actingAs($this->makeUser($role, 1));
                $this->assertFalse($target::canAccess(), "{$target} must deny {$role}");
            }

            // Null-tenant non-SuperAdmin must fail closed
            $this->actingAs($this->makeUser(RbacService::ROLE_NOC_ENGINEER, null));
            $this->assertFalse($target::canAccess(), "{$target} must deny null-tenant NocEngineer");

            $this->actingAs($this->makeUser(RbacService::ROLE_TENANT_ADMIN, null));
            $this->assertFalse($target::canAccess(), "{$target} must deny null-tenant TenantAdmin");
        }

        // Verify IpamDashboard::canViewAny() is no longer hardcoded `true`
        auth()->logout();
        $this->assertFalse(IpamDashboard::canViewAny());
        $this->actingAs($this->makeUser(RbacService::ROLE_RESELLER_AGENT, 1));
        $this->assertFalse(IpamDashboard::canViewAny());
        $this->actingAs($this->makeUser(RbacService::ROLE_NOC_ENGINEER, 1));
        $this->assertTrue(IpamDashboard::canViewAny());
    }
}
