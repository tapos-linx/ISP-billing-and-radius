<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Http\Controllers\Api\V1\BankReconciliationController;
use App\Http\Controllers\Api\V1\CommercialAndResellerController;
use App\Http\Controllers\Api\V1\CreditRiskController;
use App\Http\Controllers\Api\V1\FieldAndCpeController;
use App\Http\Controllers\Api\V1\FinancialAnomalyController;
use App\Http\Controllers\Api\V1\FinOpsAndBiController;
use App\Http\Controllers\Api\V1\FraudDetectionController;
use App\Http\Controllers\Api\V1\FundTransferController;
use App\Http\Controllers\Api\V1\HaAndBankingController;
use App\Http\Controllers\Api\V1\NetworkAndFieldIntelligenceController;
use App\Http\Controllers\Api\V1\SaasSubscriptionController;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * Permanent regression guard asserting ZERO hardcoded `?? 1` / `: 1` tenant fallbacks
 * across the entire app/Filament/ tree and all hardened API controllers, plus runtime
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

    public function test_hardened_controllers_and_entire_filament_tree_have_zero_hardcoded_tenant_fallbacks(): void
    {
        $hardenedFiles = [
            'Http/Controllers/Api/V1/FieldAndCpeController.php',
            'Http/Controllers/Api/V1/FinOpsAndBiController.php',
            'Http/Controllers/Api/V1/NetworkAndFieldIntelligenceController.php',
            'Http/Controllers/Api/V1/CreditRiskController.php',
            'Http/Controllers/Api/V1/FinancialAnomalyController.php',
            'Http/Controllers/Api/V1/FraudDetectionController.php',
            'Http/Controllers/Api/V1/CommercialAndResellerController.php',
            'Http/Controllers/Api/V1/SaasSubscriptionController.php',
            'Http/Controllers/Api/V1/BankReconciliationController.php',
            'Http/Controllers/Api/V1/FundTransferController.php',
            'Http/Controllers/Api/V1/HaAndBankingController.php',
        ];

        $filamentRoot = app_path('Filament');
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($filamentRoot));
        $scannedFilament = 0;

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = ltrim(str_replace(app_path(), '', $file->getPathname()), DIRECTORY_SEPARATOR);
            $hardenedFiles[] = $relative;
            $scannedFilament++;
        }

        $this->assertGreaterThan(50, $scannedFilament, 'Expected to scan the full app/Filament/ tree');

        $pattern = '/tenant.*(\?\?|:\s*)\s*1\b|tenant_id.*default\(1\)/';
        foreach (array_unique($hardenedFiles) as $rel) {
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

        $csvFile = UploadedFile::fake()->createWithContent('statement.csv', "date,reference_number,amount_bdt,description\n2026-12-20,REF1,100,Test\n");
        $importReq = Request::create('/api/v1/reconciliation/import-csv', 'POST', [
            'gateway' => 'bkash',
            'format' => 'standard_csv',
        ], [], ['csv_file' => $csvFile]);

        $transferReq = Request::create('/api/v1/reseller/fund-transfers', 'POST', [
            'from_wallet_id' => 'wallet-a',
            'to_wallet_id' => 'wallet-b',
            'amount_bdt' => 50,
            'reference_id' => 'REF-STRICT-'.Str::random(6),
        ]);

        $clearingReq = Request::create('/api/v1/clearing/batches', 'POST', [
            'clearing_type' => 'BEFTN',
            'invoice_ids' => [(string) Str::uuid()],
            'originator_info' => [
                'bank_code' => 'BB',
                'routing_no' => '010203040',
                'account_no' => '1234567890',
                'name' => 'Test ISP',
            ],
        ]);

        $calls = [
            fn () => app(FieldAndCpeController::class)->listWarehouses(Request::create('/api/v1/inventory/warehouses')),
            fn () => app(FieldAndCpeController::class)->listInventoryItems(Request::create('/api/v1/inventory/items')),
            fn () => app(FieldAndCpeController::class)->listInventoryMovements(Request::create('/api/v1/inventory/movements')),
            fn () => app(FinOpsAndBiController::class)->getExecutiveBiOverview(Request::create('/api/v1/analytics/bi-overview')),
            fn () => app(NetworkAndFieldIntelligenceController::class)->getPeeringRatios(Request::create('/api/v1/network/bgp/ratios')),
            fn () => app(NetworkAndFieldIntelligenceController::class)->getDnsCompliance(Request::create('/api/v1/network/dns/summary')),
            fn () => app(CreditRiskController::class)->strategies(),
            fn () => app(FinancialAnomalyController::class)->detect(),
            fn () => app(FraudDetectionController::class)->indexCases(Request::create('/api/v1/fraud/cases')),
            fn () => app(CommercialAndResellerController::class)->getResellerWallet(Request::create('/api/v1/reseller/wallets/1'), 1),
            fn () => app(SaasSubscriptionController::class)->generateInvoice((string) Str::uuid()),
            fn () => app(BankReconciliationController::class)->importCsv($importReq),
            fn () => app(FundTransferController::class)->initiate($transferReq),
            fn () => app(HaAndBankingController::class)->generateClearingBatch($clearingReq),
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
        $superAdminCalls = [
            fn () => app(FinOpsAndBiController::class)->getExecutiveBiOverview(Request::create('/api/v1/analytics/bi-overview')),
            fn () => app(CreditRiskController::class)->strategies(),
            fn () => app(BankReconciliationController::class)->importCsv($importReq),
            fn () => app(HaAndBankingController::class)->generateClearingBatch($clearingReq),
        ];

        foreach ($superAdminCalls as $idx => $call) {
            try {
                $call();
                $this->fail("Expected HTTP 403 for SuperAdmin missing context call #{$idx}");
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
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
        $this->postJson('/api/v1/clearing/batches', [
            'tenant_id' => 2,
            'clearing_type' => 'BEFTN',
            'invoice_ids' => [(string) Str::uuid()],
            'originator_info' => [
                'bank_code' => 'BB',
                'routing_no' => '010203040',
                'account_no' => '1234567890',
                'name' => 'Cross Tenant ISP',
            ],
        ], $tenant1Admin)->assertStatus(403);

        $csvFile = UploadedFile::fake()->createWithContent('idor.csv', "date,reference_number,amount_bdt,description\n2026-12-20,IDOR1,100,Test\n");
        $this->post('/api/v1/reconciliation/import-csv', [
            'tenant_id' => 2,
            'gateway' => 'bkash',
            'format' => 'standard_csv',
            'csv_file' => $csvFile,
        ], $tenant1Admin)->assertStatus(403);

        $tenant1Reseller = $this->apiAuthHeaders(RbacService::ROLE_RESELLER_AGENT, 1);
        $this->getJson('/api/v1/reseller/wallets/1?tenant_id=2', $tenant1Reseller)->assertStatus(403);
    }
}
