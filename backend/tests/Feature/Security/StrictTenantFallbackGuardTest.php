<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Http\Controllers\Api\V1\FieldAndCpeController;
use App\Http\Controllers\Api\V1\FinOpsAndBiController;
use App\Http\Controllers\Api\V1\NetworkAndFieldIntelligenceController;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * Permanent regression guard asserting ZERO hardcoded `?? 1` tenant fallbacks
 * in the hardened controllers, reconciliation pages, and widgets, plus runtime
 * fail-closed 403 behavior for null-tenant and cross-tenant IDOR requests.
 */
class StrictTenantFallbackGuardTest extends TestCase
{
    use AuthenticatesApiUsers;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();
    }

    protected function tearDown(): void
    {
        Auth::forgetUser();
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    private function nullTenantUser(string $role = RbacService::ROLE_TENANT_ADMIN): User
    {
        $user = new User;
        $user->forceFill([
            'id' => random_int(100000, 999999),
            'name' => 'Null Tenant Actor',
            'email' => 'strict_null_'.Str::random(8).'@example.test',
            'role' => $role,
            'status' => 'active',
            'tenant_id' => null,
        ]);

        return $user;
    }

    public function test_hardened_controllers_pages_and_widgets_have_zero_hardcoded_tenant_fallbacks(): void
    {
        $hardenedFiles = [
            'Http/Controllers/Api/V1/FieldAndCpeController.php',
            'Http/Controllers/Api/V1/FinOpsAndBiController.php',
            'Http/Controllers/Api/V1/NetworkAndFieldIntelligenceController.php',
            'Filament/BankReconciliation/BankReconciliationPage.php',
            'Filament/BankReconciliation/Pages/ImportBankStatementPage.php',
            'Filament/Widgets/AiCopilotDrawerWidget.php',
            'Filament/Widgets/NocTelemetryStripWidget.php',
        ];

        $pattern = '/tenant.*(\?\?|:\s*)\s*1\b|tenant_id.*default\(1\)/';
        foreach ($hardenedFiles as $rel) {
            $lines = file(app_path($rel)) ?: [];
            foreach ($lines as $i => $line) {
                $this->assertDoesNotMatchRegularExpression(
                    $pattern,
                    $line,
                    sprintf('Hardcoded tenant fallback found at %s:%d', $rel, $i + 1)
                );
            }
        }
    }

    public function test_refactored_controllers_fail_closed_for_null_tenant_and_super_admin_missing_context(): void
    {
        $nullAdmin = $this->nullTenantUser(RbacService::ROLE_TENANT_ADMIN);
        Auth::setUser($nullAdmin);

        $calls = [
            fn () => app(FieldAndCpeController::class)->listWarehouses(Request::create('/api/v1/inventory/warehouses')),
            fn () => app(FieldAndCpeController::class)->listInventoryItems(Request::create('/api/v1/inventory/items')),
            fn () => app(FieldAndCpeController::class)->listInventoryMovements(Request::create('/api/v1/inventory/movements')),
            fn () => app(FinOpsAndBiController::class)->getExecutiveBiOverview(Request::create('/api/v1/analytics/bi-overview')),
            fn () => app(NetworkAndFieldIntelligenceController::class)->getPeeringRatios(Request::create('/api/v1/network/bgp/ratios')),
            fn () => app(NetworkAndFieldIntelligenceController::class)->getDnsCompliance(Request::create('/api/v1/network/dns/summary')),
        ];

        foreach ($calls as $idx => $call) {
            try {
                $call();
                $this->fail("Expected HTTP 403 for null-tenant call #{$idx}");
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }

        // SuperAdmin without explicit tenant_id or TenantContext also fails closed (no fallback to 1)
        Auth::setUser($this->nullTenantUser(RbacService::ROLE_SUPER_ADMIN));
        try {
            app(FinOpsAndBiController::class)->getExecutiveBiOverview(Request::create('/api/v1/analytics/bi-overview'));
            $this->fail('Expected HTTP 403 for SuperAdmin with zero tenant context');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_refactored_controllers_reject_cross_tenant_idor_requests_with_403(): void
    {
        $tenant1Admin = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        $this->getJson('/api/v1/analytics/bi-overview?tenant_id=2', $tenant1Admin)->assertStatus(403);
        $this->postJson('/api/v1/analytics/capacity/forecast', [
            'tenant_id' => 2,
            'metric_type' => 'bandwidth_mbps',
            'region' => 'Dhaka',
        ], $tenant1Admin)->assertStatus(403);
        $this->postJson('/api/v1/field-ops/inventory/warehouses', [
            'tenant_id' => 2,
            'name' => 'Cross Tenant WH',
            'location' => 'Sylhet',
        ], $tenant1Admin)->assertStatus(403);
    }
}
