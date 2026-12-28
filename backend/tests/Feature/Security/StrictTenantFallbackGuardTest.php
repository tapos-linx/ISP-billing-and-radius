<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Actions\Noc\ForceDisconnectPppoeAction;
use App\Http\Controllers\Api\V1\BankReconciliationController;
use App\Http\Controllers\Api\V1\CommercialAndResellerController;
use App\Http\Controllers\Api\V1\CreditRiskController;
use App\Http\Controllers\Api\V1\EnterpriseAndVoipController;
use App\Http\Controllers\Api\V1\FaultCorrelationController;
use App\Http\Controllers\Api\V1\FieldAndCpeController;
use App\Http\Controllers\Api\V1\FinancialAnomalyController;
use App\Http\Controllers\Api\V1\FinOpsAndBiController;
use App\Http\Controllers\Api\V1\FraudDetectionController;
use App\Http\Controllers\Api\V1\FundTransferController;
use App\Http\Controllers\Api\V1\HaAndBankingController;
use App\Http\Controllers\Api\V1\HelpdeskController;
use App\Http\Controllers\Api\V1\NetworkAndFieldIntelligenceController;
use App\Http\Controllers\Api\V1\RegionController;
use App\Http\Controllers\Api\V1\SaasSubscriptionController;
use App\Http\Controllers\Api\V1\SipSignalingController;
use App\Http\Controllers\Api\V1\VendorCertCenterController;
use App\Models\User;
use App\Services\Branding\BrandingService;
use App\Services\ClickHouse\ClickHouseService;
use App\Services\Operations\DisasterRecoveryDrillService;
use App\Services\Radius\AnycastRadiusTopologyService;
use App\Services\Rbac\RbacService;
use App\Services\Reseller\ProfitabilityService;
use App\Services\Subscriber\ExportService;
use App\Services\Subscriber\ImportService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * Permanent repo-wide regression guard asserting ZERO hardcoded `?? 1` / `: 1` tenant
 * fallbacks across ALL of backend/app/ (Controllers, Filament, Services, Actions,
 * Console, Jobs, Models, Providers, etc.), plus runtime fail-closed assertions.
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

    public function test_entire_backend_app_tree_has_zero_hardcoded_tenant_fallbacks(): void
    {
        $patterns = [
            '/\$(?:tenant(?:_id)?|tenantId)\b[^;\n]*(?:\?\?|:\s*)\s*1\b/i',
            '/\btenant_id\b[^;\n]*\bdefault\s*\(\s*1\s*\)/i',
        ];
        $root = app_path();
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        $scanned = 0;

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $rel = ltrim(str_replace(app_path(), '', $file->getPathname()), DIRECTORY_SEPARATOR);
            $lines = file($file->getPathname()) ?: [];
            foreach ($lines as $i => $line) {
                $trimmed = ltrim($line);
                if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '*') || str_starts_with($trimmed, '/*')) {
                    continue;
                }
                foreach ($patterns as $pattern) {
                    $this->assertDoesNotMatchRegularExpression(
                        $pattern,
                        $line,
                        sprintf('Hardcoded tenant fallback found at %s:%d', $rel, $i + 1)
                    );
                }
            }
            $scanned++;
        }

        $this->assertGreaterThan(300, $scanned, 'Expected to scan the entire backend/app/ tree');
    }

    public function test_wave3_services_action_and_command_fail_closed_without_tenant_id(): void
    {
        app(TenantContext::class)->reset();

        $runtimeCalls = [
            fn () => app(BrandingService::class)->getBranding(),
            fn () => app(ProfitabilityService::class)->getAllResellerProfitability(),
            fn () => app(ImportService::class)->createBatch(['file_name' => 'a.csv', 'file_path' => '/tmp/a.csv']),
            fn () => app(ExportService::class)->createBatch(),
        ];

        foreach ($runtimeCalls as $idx => $call) {
            try {
                $call();
                $this->fail("Expected RuntimeException for missing TenantContext call #{$idx}");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        $invalidArgCalls = [
            fn () => app(ClickHouseService::class)->insertIpdrBatch([['username' => 'u1', 'framed_ip' => '100.64.0.1']]),
            fn () => app(AnycastRadiusTopologyService::class)->registerNode([
                'node_code' => 'N1',
                'region' => 'dhaka',
                'pop_name' => 'POP1',
                'vip_ipv4' => '10.0.0.1',
                'physical_ip' => '10.0.0.2',
            ]),
            fn () => app(DisasterRecoveryDrillService::class)->executeDrill('citus_worker_loss', 'tester'),
            fn () => app(ForceDisconnectPppoeAction::class)->execute(
                username: 'pppoe_u1',
                subscriberId: (string) Str::uuid(),
                reason: 'test',
                userContext: ['user_id' => 42, 'permissions' => ['noc.disconnect_session']]
            ),
        ];

        foreach ($invalidArgCalls as $idx => $call) {
            try {
                $call();
                $this->fail("Expected InvalidArgumentException for missing tenant_id call #{$idx}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $exitCode = Artisan::call('carrier:onboard-hardware', [
            '--type' => 'mikrotik',
            '--ip' => '10.200.9.1',
            '--secret' => 'SecretPass#123',
        ]);
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('--tenant-id', Artisan::output());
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
            fn () => app(RegionController::class)->dashboard(),
            fn () => app(VendorCertCenterController::class)->dashboard('vendor-1'),
            fn () => app(FaultCorrelationController::class)->index(Request::create('/api/v1/fault-correlations')),
            fn () => app(HelpdeskController::class)->cannedReplies(),
        ];

        foreach ($calls as $idx => $call) {
            try {
                $call();
                $this->fail("Expected HTTP 403 for null-tenant call #{$idx}");
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }

        // Unauthenticated M2M callbacks return 422 when explicit tenant_id is omitted (never fall back to 1)
        Auth::forgetUser();
        $m2mCalls = [
            fn () => app(SipSignalingController::class)->authorizeInvite(Request::create('/api/v1/sip/authorize-invite', 'POST', [
                'call_id' => 'call-strict-1',
                'caller_e164' => '+8801700000001',
                'callee_e164' => '+8801700000002',
            ])),
            fn () => app(EnterpriseAndVoipController::class)->ingestVoipCdr(Request::create('/api/v1/voip/cdrs', 'POST', [
                'caller_e164' => '+8801700000001',
                'callee_e164' => '+8801700000002',
                'started_at' => now()->subMinute()->toDateTimeString(),
                'ended_at' => now()->toDateTimeString(),
            ])),
        ];

        foreach ($m2mCalls as $idx => $call) {
            try {
                $call();
                $this->fail("Expected HTTP 422 for unauthenticated M2M call missing tenant_id #{$idx}");
            } catch (HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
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
