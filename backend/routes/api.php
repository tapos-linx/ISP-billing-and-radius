<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\AamarPayWebhookController;
use App\Http\Controllers\Api\V1\AgentCommissionController;
use App\Http\Controllers\Api\V1\AgentController;
use App\Http\Controllers\Api\V1\AiCopilotController;
use App\Http\Controllers\Api\V1\AttendanceController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BankReconciliationController;
use App\Http\Controllers\Api\V1\BillingLifecycleController;
use App\Http\Controllers\Api\V1\BrandingController;
use App\Http\Controllers\Api\V1\BtrcComplianceController;
use App\Http\Controllers\Api\V1\CardPaymentController;
use App\Http\Controllers\Api\V1\CashCollectionReceiptController;
use App\Http\Controllers\Api\V1\CommercialAndResellerController;
use App\Http\Controllers\Api\V1\CreditRiskController;
use App\Http\Controllers\Api\V1\DesignationController;
use App\Http\Controllers\Api\V1\EmployeeAdvanceController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\EmployeeDepartmentController;
use App\Http\Controllers\Api\V1\EmployeeLoanController;
use App\Http\Controllers\Api\V1\EnterpriseAndVoipController;
use App\Http\Controllers\Api\V1\FaultCorrelationController;
use App\Http\Controllers\Api\V1\FieldAndCpeController;
use App\Http\Controllers\Api\V1\FinancialAnomalyController;
use App\Http\Controllers\Api\V1\FinOpsAndBiController;
use App\Http\Controllers\Api\V1\FraudDetectionController;
use App\Http\Controllers\Api\V1\FundTransferController;
use App\Http\Controllers\Api\V1\GeographicHierarchyController;
use App\Http\Controllers\Api\V1\HaAndBankingController;
use App\Http\Controllers\Api\V1\HelpdeskController;
use App\Http\Controllers\Api\V1\HotspotVoucherController;
use App\Http\Controllers\Api\V1\ImportController;
use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\IpamController;
use App\Http\Controllers\Api\V1\IpdrController;
use App\Http\Controllers\Api\V1\IpPoolController;
use App\Http\Controllers\Api\V1\LeaveController;
use App\Http\Controllers\Api\V1\MetricsController;
use App\Http\Controllers\Api\V1\MfsWebhookController;
use App\Http\Controllers\Api\V1\MikrotikImportPreviewController;
use App\Http\Controllers\Api\V1\MikrotikRadiusDiffController;
use App\Http\Controllers\Api\V1\MobileSelfCareController;
use App\Http\Controllers\Api\V1\NetworkAndFieldIntelligenceController;
use App\Http\Controllers\Api\V1\NetworkMapController;
use App\Http\Controllers\Api\V1\NetworkOperationsController;
use App\Http\Controllers\Api\V1\NetworkSyncController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OltTelemetryController;
use App\Http\Controllers\Api\V1\PayrollController;
use App\Http\Controllers\Api\V1\RegionController;
use App\Http\Controllers\Api\V1\RouterReconciliationController;
use App\Http\Controllers\Api\V1\SaasSubscriptionController;
use App\Http\Controllers\Api\V1\SalaryStructureController;
use App\Http\Controllers\Api\V1\SipSignalingController;
use App\Http\Controllers\Api\V1\SmsSendController;
use App\Http\Controllers\Api\V1\SslCommerzWebhookController;
use App\Http\Controllers\Api\V1\SubscriberController;
use App\Http\Controllers\Api\V1\SubscriberSearchController;
use App\Http\Controllers\Api\V1\SupportBotController;
use App\Http\Controllers\Api\V1\TenantController;
use App\Http\Controllers\Api\V1\TrafficAndAaaController;
use App\Http\Controllers\Api\V1\VendorCertCenterController;
use App\Http\Controllers\Api\V1\WalledGardenPayController;
use App\Http\Controllers\AuditTrackerController;
use App\Http\Controllers\Portal\PortalDashboardController;
use App\Http\Middleware\VerifyMfsReplayProtection;
use App\Jobs\ExpireOverdueSubscribersJob;
use App\Services\Rbac\RbacService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Stage 8, 12 & Phase 4/6 Complete Carrier API Routes
|--------------------------------------------------------------------------
*/
Route::prefix('v1')->middleware(['throttle:api'])->group(function (): void {
    // Public health check with stricter limit
    Route::get('/health', function () {
        DB::select('SELECT 1');
        $redisPing = Redis::ping();

        return response()->json([
            'status' => 'ok',
            'citus' => 'connected',
            'redis' => (string) $redisPing,
        ]);
    })->middleware('throttle:public-api');

    // Gemini Progress Tracking & Audit Endpoint
    // Gated behind config('features.gemini_audit') — default OFF for production safety
    if (config('features.gemini_audit')) {
        Route::get('/gemini/audit-tracker', [AuditTrackerController::class, 'api'])->middleware('throttle:public-api');
    }

    // Fiber Prism Subscriber Portal Live Telemetry.
    // Public by design (a subscriber looks up their own status), but a caller
    // that presents a Bearer token is bound to that actor's tenant before any
    // subscriber row is read, so an authenticated tenant actor cannot reach
    // another tenant's subscriber by guessing a subscriber_id.
    Route::get('/portal/status', [PortalDashboardController::class, 'status'])
        ->middleware(['auth.token.optional', 'throttle:public-api']);

    // Phase 4: Prometheus SLA Scrape Endpoint
    Route::get('/metrics', [MetricsController::class, 'metrics'])->middleware('throttle:public-api');

    // MFS Fintech Webhooks (HMAC-SHA256 + Redis SETNX Nonce & Idempotency)
    Route::middleware([VerifyMfsReplayProtection::class, 'throttle:mfs-webhook'])->group(function (): void {
        Route::post('/webhooks/bkash', [MfsWebhookController::class, 'handleBkash']);
        Route::post('/webhooks/nagad', [MfsWebhookController::class, 'handleNagad']);
    });

    // Cloud Scheduler 00:01 AM Dhaka Expiry Job — Admin only (tenant-scoped)
    Route::post('/jobs/expire-overdue', function (Request $request) {
        $user = Auth::user();
        $isSuperAdmin = $user !== null && app(RbacService::class)->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN;

        if (! $isSuperAdmin) {
            if ($user === null || $user->tenant_id === null) {
                return response()->json(['error' => 'Forbidden', 'message' => 'Tenant context is required.'], 403);
            }
            $tenantId = (int) $user->tenant_id;
            $requested = $request->input('tenant_id');
            if ($requested !== null && (int) $requested !== $tenantId) {
                return response()->json(['error' => 'Forbidden', 'message' => 'Cross-tenant dispatch denied.'], 403);
            }
        } else {
            $rawTenantId = $request->input('tenant_id', $user->tenant_id);
            if ($rawTenantId === null) {
                return response()->json(['error' => 'Forbidden', 'message' => 'Tenant context is required.'], 403);
            }
            $tenantId = (int) $rawTenantId;
        }

        ExpireOverdueSubscribersJob::dispatch($tenantId);

        return response()->json(['status' => 'queued', 'tenant_id' => $tenantId]);
    })->middleware(['auth.token', 'throttle:auth-endpoints', 'role:SuperAdmin,TenantAdmin']);

    // Token Authentication Endpoints (login rate-limited; me/logout require auth.token)
    Route::prefix('auth')->group(function (): void {
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:auth-endpoints');
        Route::middleware(['auth.token', 'throttle:api-v1'])->group(function (): void {
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/logout', [AuthController::class, 'logout']);
        });
    });

    // Gemini API NOC Copilot — Authenticated + RBAC
    Route::post('/ai/diagnose', [AiCopilotController::class, 'diagnose'])->middleware(['auth.token', 'throttle:ai-endpoints', 'permission:subscribers.view']);

    // Release 2.0 (Epic 1): Wi-Fi Hotspot Voucher Management Endpoints
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('hotspot')->group(function (): void {
        Route::post('/profiles', [HotspotVoucherController::class, 'createProfile'])->middleware('permission:subscribers.create');
        Route::post('/vouchers/generate', [HotspotVoucherController::class, 'generateBatch'])->middleware('permission:subscribers.create');
        Route::post('/login', [CommercialAndResellerController::class, 'authenticateVoucher'])->middleware('permission:subscribers.view');
    });
    // Public hotspot read-only endpoints
    Route::get('/hotspot/profiles', [HotspotVoucherController::class, 'indexProfiles'])->middleware('throttle:public-api');
    Route::get('/hotspot/vouchers/{code}', [HotspotVoucherController::class, 'getVoucher'])->middleware('throttle:public-api');
    Route::get('/hotspot/vouchers/{code}/receipt', [HotspotVoucherController::class, 'renderReceipt'])->middleware('throttle:public-api');
    Route::post('/hotspot/vouchers/auth-verify', [HotspotVoucherController::class, 'authVerify'])->middleware(['auth.m2m', 'throttle:public-webhook']);
    Route::post('/hotspot/vouchers/{code}/consume', [HotspotVoucherController::class, 'consumeQuota'])->middleware(['auth.m2m', 'throttle:public-webhook']);
    Route::get('/hotspot/portal', [CommercialAndResellerController::class, 'renderCaptivePortal'])->middleware('throttle:public-api');
    Route::get('/hotspot/wispr', [CommercialAndResellerController::class, 'getWisprXml'])->middleware('throttle:public-api');

    // Release 2.0 (Epic 3): ClickHouse BTRC 2-Year IPDR Telemetry Endpoints — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('ipdr')->group(function (): void {
        Route::get('/status', [IpdrController::class, 'status'])->middleware('permission:reports.audit');
        Route::get('/search', [IpdrController::class, 'search'])->middleware('permission:reports.audit');
    });
    // Public IPDR ingest (external telemetry collector)
    Route::post('/ipdr/ingest', [IpdrController::class, 'ingest'])->middleware(['auth.m2m', 'throttle:public-webhook']);

    // P0: Billing Lifecycle (Pro-Rata, Credit Notes, Refunds & Dunning) — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('billing')->group(function (): void {
        Route::post('/plan-change/calculate', [BillingLifecycleController::class, 'calculatePlanChange'])->middleware('permission:invoices.view');
        Route::post('/plan-change/apply', [BillingLifecycleController::class, 'applyPlanChange'])->middleware('permission:subscribers.update');
        Route::post('/invoices/{id}/credit-note', [BillingLifecycleController::class, 'issueCreditNote'])->middleware('permission:invoices.settle');
        Route::post('/invoices/{id}/void', [BillingLifecycleController::class, 'voidInvoice'])->middleware('permission:invoices.settle');
        Route::post('/payments/{id}/refund', [BillingLifecycleController::class, 'processRefund'])->middleware('permission:payments.refund');
        Route::post('/dunning/process', [BillingLifecycleController::class, 'processDunning'])->middleware('role:SuperAdmin|BillingAuditor');
        Route::post('/subscribers/{id}/vacation-mode', [BillingLifecycleController::class, 'setVacationMode'])->middleware('permission:subscribers.update');
        Route::get('/walled-garden/summary', [WalledGardenPayController::class, 'summary'])->middleware('permission:invoices.view');
        Route::post('/router-reconciliation/run', [RouterReconciliationController::class, 'run'])->middleware('permission:subscribers.view');
        Route::get('/router-reconciliation/queue', [RouterReconciliationController::class, 'queue'])->middleware('permission:subscribers.view');
        Route::post('/router-backups', [RouterReconciliationController::class, 'recordBackup'])->middleware('permission:subscribers.create');
        Route::get('/router-backups', [RouterReconciliationController::class, 'listBackups'])->middleware('permission:nas.view');
        Route::get('/support/subscribers/{username}', [RouterReconciliationController::class, 'supportView'])->middleware(['permission:subscribers.view', 'permission:radius.view_sessions']);
        Route::get('/compliance/cgnat-lookup', [BtrcComplianceController::class, 'cgnatLookup'])->middleware('permission:subscribers.view');
        Route::post('/compliance/reports/sign', [BtrcComplianceController::class, 'signReport'])->middleware('permission:subscribers.view');
        Route::post('/compliance/reports/verify', [BtrcComplianceController::class, 'verifyReport'])->middleware('permission:subscribers.view');
        Route::get('/compliance/dis-export', [BtrcComplianceController::class, 'disExport'])->middleware('permission:subscribers.view');
        Route::get('/compliance/vat-summary', [BtrcComplianceController::class, 'vatSummary'])->middleware('permission:invoices.view');
        Route::post('/olt/telemetry/ingest', [OltTelemetryController::class, 'ingest'])->middleware('permission:subscribers.create');
        Route::get('/olt/faults', [OltTelemetryController::class, 'faults'])->middleware('permission:subscribers.view');
    });

    // P0-7: Universal Card Payment Gateway Endpoints
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('payments/card')->group(function (): void {
        Route::post('/initiate', [CardPaymentController::class, 'initiate'])->middleware('permission:payments.view');
    });
    // Public webhooks (payment gateways call these directly — no auth.token)
    Route::post('/sslcommerz/ipn', [SslCommerzWebhookController::class, 'ipn'])->middleware([VerifyMfsReplayProtection::class, 'throttle:public-webhook']);
    Route::post('/aamarpay/ipn', [AamarPayWebhookController::class, 'ipn'])->middleware([VerifyMfsReplayProtection::class, 'throttle:public-webhook']);
    Route::post('/stripe/webhook', [CardPaymentController::class, 'handleStripeWebhook'])->middleware('throttle:public-webhook');
    Route::post('/webhooks/sslcommerz/ipn', [SslCommerzWebhookController::class, 'ipn'])->middleware([VerifyMfsReplayProtection::class, 'throttle:public-webhook']);
    Route::post('/webhooks/aamarpay/ipn', [AamarPayWebhookController::class, 'ipn'])->middleware([VerifyMfsReplayProtection::class, 'throttle:public-webhook']);

    // P0-3: IPAM Endpoints — Tenant-isolated IP address management
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('network/ipam')->group(function (): void {
        Route::get('/pools', [IpamController::class, 'index'])->middleware('permission:ip_pools.view');
        Route::get('/assignments', [IpamController::class, 'assignments'])->middleware('permission:ip_pools.view');
        Route::post('/allocate', [IpamController::class, 'allocate'])->middleware('permission:ip_pools.manage');
        Route::post('/assignment', [IpamController::class, 'createAssignment'])->middleware('permission:ip_pools.manage');
        Route::post('/release', [IpamController::class, 'release'])->middleware('permission:ip_pools.manage');
        Route::get('/conflict-check', [IpamController::class, 'checkConflict'])->middleware('permission:ip_pools.view');
    });

    // P0-9 to P0-12: Network Operations, MikroTik, OLT, Polling & IPAM — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('network')->group(function (): void {
        Route::get('/mikrotik/sessions', [NetworkOperationsController::class, 'getMikrotikSessions'])->middleware('permission:radius.view_sessions');
        Route::get('/mikrotik/{nasId}/import-preview', [MikrotikImportPreviewController::class, 'show'])
            ->whereNumber('nasId')
            ->middleware('permission:nas.view');
        Route::get('/mikrotik/{nasId}/radius-diff', [MikrotikRadiusDiffController::class, 'show'])
            ->whereNumber('nasId')
            ->middleware('permission:nas.view');
        Route::get('/map', [NetworkMapController::class, 'map'])->middleware('permission:nas.view');
        Route::get('/outage-impact', [NetworkMapController::class, 'outageImpact'])->middleware('permission:nas.view');
        Route::post('/mikrotik/backup', [NetworkOperationsController::class, 'triggerMikrotikBackup'])->middleware('permission:radius.coa');
        Route::get('/olts/{id}/autofind', [NetworkOperationsController::class, 'discoverOlts'])->middleware('role:NocEngineer');
        Route::post('/olts/{id}/provision', [NetworkOperationsController::class, 'provisionOnu'])->middleware('permission:config.push');
        Route::get('/ipam/split', [NetworkOperationsController::class, 'splitSubnet'])->middleware('permission:ip_pools.manage');
        Route::get('/ipam/abuse-lookup', [NetworkOperationsController::class, 'lookupAbuse'])->middleware('permission:ip_pools.view');
    });
    // Device polling — Authenticated + RBAC
    Route::get('/devices/poll', [NetworkOperationsController::class, 'pollDevices'])->middleware(['auth.token', 'throttle:api-v1', 'permission:nas.manage']);

    // P0-13: Helpdesk Ticketing Endpoints — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('helpdesk')->group(function (): void {
        Route::get('/tickets', [HelpdeskController::class, 'index'])->middleware('permission:support.view');
        Route::post('/tickets', [HelpdeskController::class, 'store'])->middleware('permission:support.create');
        Route::get('/tickets/{id}', [HelpdeskController::class, 'show'])->middleware('permission:support.view');
        Route::post('/tickets/{id}/comments', [HelpdeskController::class, 'addComment'])->middleware('permission:support.create');
        Route::post('/tickets/{id}/resolve', [HelpdeskController::class, 'resolve'])->middleware('permission:support.update');
        Route::get('/canned-replies', [HelpdeskController::class, 'cannedReplies'])->middleware('permission:support.view');
    });

    // Phase 2 (P1 Batch 1): AAA, Traffic & Bandwidth Engineering Endpoints — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('traffic')->group(function (): void {
        Route::post('/fup/check', [TrafficAndAaaController::class, 'checkFup'])->middleware('permission:subscribers.view');
        Route::post('/fup/topup', [TrafficAndAaaController::class, 'purchaseTopup'])->middleware('permission:subscribers.update');
        Route::post('/time-of-day/evaluate', [TrafficAndAaaController::class, 'evaluateTimeOfDayBoost'])->middleware('permission:subscribers.update');
        Route::post('/vsa/format', [TrafficAndAaaController::class, 'formatVendorVsa'])->middleware('permission:subscribers.view');
        Route::post('/cgnat/allocate', [TrafficAndAaaController::class, 'allocateCgnat'])->middleware('permission:ip_pools.manage');
        Route::get('/cgnat/correlate', [TrafficAndAaaController::class, 'correlateCgnat'])->middleware('permission:ip_pools.view');
    });
    // Public NetFlow ingest webhook (machine-to-machine telemetry; auth pending)
    Route::post('/netflow/ingest', [TrafficAndAaaController::class, 'ingestNetflow'])->middleware(['auth.m2m', 'throttle:public-webhook']);
    // NetFlow breakdown — Authenticated + RBAC
    Route::get('/netflow/breakdown', [TrafficAndAaaController::class, 'getTrafficBreakdown'])->middleware(['auth.token', 'throttle:api-v1', 'permission:subscribers.view']);

    // Phase 2 (P1 Batch 2): CPE Management & TR-069 Endpoints — Authenticated + RBAC for destructive actions
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('cpe')->group(function (): void {
        Route::post('/reboot', [FieldAndCpeController::class, 'rebootCpe'])->middleware('permission:subscribers.update');
        Route::post('/wifi', [FieldAndCpeController::class, 'configureWifi'])->middleware('permission:subscribers.update');
        Route::post('/pppoe', [FieldAndCpeController::class, 'provisionWanPppoe'])->middleware('permission:subscribers.update');
        Route::post('/alarms/suppress', [FieldAndCpeController::class, 'suppressAlarms'])->middleware('permission:nas.manage');
        Route::post('/alarms/{id}/resolve', [FieldAndCpeController::class, 'resolveParentAlarm'])->middleware('permission:nas.manage');
    });
    // Public CPE alarm webhook (external device callbacks; auth pending)
    Route::post('/cpe/alarms/event', [FieldAndCpeController::class, 'handleAlarmEvent'])->middleware(['auth.m2m', 'throttle:public-webhook']);
    // Active CPE alarms — Authenticated + RBAC
    Route::get('/cpe/alarms/active', [FieldAndCpeController::class, 'getActiveAlarms'])->middleware(['auth.token', 'throttle:api-v1', 'permission:nas.view']);

    // Phase 2 (P1 Batch 2): Field Workforce & Inventory Endpoints — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('field-ops')->group(function (): void {
        Route::post('/technicians', [FieldAndCpeController::class, 'registerTechnician'])->middleware('permission:subscribers.create');
        Route::post('/technicians/{id}/location', [FieldAndCpeController::class, 'updateTechnicianLocation'])->middleware('permission:subscribers.update');
        Route::post('/work-orders', [FieldAndCpeController::class, 'createWorkOrder'])->middleware('permission:subscribers.create');
        Route::post('/work-orders/{id}/assign', [FieldAndCpeController::class, 'assignWorkOrder'])->middleware('permission:subscribers.update');
        Route::post('/work-orders/{id}/complete', [FieldAndCpeController::class, 'completeWorkOrder'])->middleware('permission:subscribers.update');
        Route::post('/inventory/warehouses', [FieldAndCpeController::class, 'createWarehouse'])->middleware('permission:subscribers.create');
        Route::post('/inventory/items', [FieldAndCpeController::class, 'receiveItem'])->middleware('permission:subscribers.create');
        Route::post('/inventory/items/{id}/assign', [FieldAndCpeController::class, 'assignItemToSubscriber'])->middleware('permission:subscribers.update');
        Route::post('/inventory/items/{id}/return', [FieldAndCpeController::class, 'returnItemToWarehouse'])->middleware('permission:subscribers.update');
    });
    // Warehouse stock lookup — Authenticated + RBAC
    Route::get('/field-ops/inventory/warehouses/{id}/stock', [FieldAndCpeController::class, 'getWarehouseStock'])->middleware(['auth.token', 'throttle:api-v1', 'permission:subscribers.view']);

    // P0-1: Inventory & Procurement GUI Endpoints — Tenant-scoped
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('inventory')->group(function (): void {
        // Warehouses
        Route::get('/warehouses', [FieldAndCpeController::class, 'listWarehouses'])->middleware('permission:inventory.view');
        Route::post('/warehouses', [FieldAndCpeController::class, 'createWarehouse'])->middleware('permission:inventory.create');
        Route::put('/warehouses/{warehouseId}', [FieldAndCpeController::class, 'updateWarehouse'])->middleware('permission:inventory.edit');
        Route::delete('/warehouses/{warehouseId}', [FieldAndCpeController::class, 'deleteWarehouse'])->middleware('permission:inventory.delete');

        // Items
        Route::get('/items', [FieldAndCpeController::class, 'listInventoryItems'])->middleware('permission:inventory.view');
        Route::post('/items', [FieldAndCpeController::class, 'receiveItem'])->middleware('permission:inventory.create');
        Route::put('/items/{itemId}', [FieldAndCpeController::class, 'updateInventoryItem'])->middleware('permission:inventory.edit');
        Route::delete('/items/{itemId}', [FieldAndCpeController::class, 'deleteInventoryItem'])->middleware('permission:inventory.delete');
        Route::post('/items/{itemId}/assign', [FieldAndCpeController::class, 'assignItemToSubscriber'])->middleware('permission:inventory.assign');
        Route::post('/items/{itemId}/return', [FieldAndCpeController::class, 'returnItemToWarehouse'])->middleware('permission:inventory.return');

        // Movements (read-only history)
        Route::get('/movements', [FieldAndCpeController::class, 'listInventoryMovements'])->middleware('permission:inventory.view');

        // Stock lookup
        Route::get('/warehouses/{warehouseId}/stock', [FieldAndCpeController::class, 'getWarehouseStock'])->middleware('permission:subscribers.view');
    });

    // Phase 2 (P1 Batch 3): Commercial CRM, eKYC, Reseller & Self-Signup Endpoints — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('crm')->group(function (): void {
        Route::post('/leads', [CommercialAndResellerController::class, 'createLead'])->middleware('permission:subscribers.create');
        Route::post('/leads/{id}/feasibility', [CommercialAndResellerController::class, 'checkFeasibility'])->middleware('permission:subscribers.view');
        Route::post('/leads/{id}/quote', [CommercialAndResellerController::class, 'generateQuote'])->middleware('permission:subscribers.create');
        Route::post('/leads/{id}/convert', [CommercialAndResellerController::class, 'convertLead'])->middleware('permission:subscribers.create');
    });

    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('compliance/ecaf')->group(function (): void {
        Route::post('/', [CommercialAndResellerController::class, 'submitEcaf'])->middleware('permission:subscribers.create');
        Route::post('/{id}/verify', [CommercialAndResellerController::class, 'verifyEcaf'])->middleware('permission:subscribers.view');
        Route::get('/{id}/export', [CommercialAndResellerController::class, 'exportBtrcAudit'])->middleware('permission:reports.audit');
    });

    Route::middleware(['auth.token', 'throttle:api-v1', 'role:ResellerAgent'])->prefix('reseller')->group(function (): void {
        Route::get('/wallets/{resellerId}', [CommercialAndResellerController::class, 'getResellerWallet']);
        Route::post('/wallets/{walletId}/topup', [CommercialAndResellerController::class, 'topupResellerWallet']);
        Route::post('/wallets/{walletId}/activate', [CommercialAndResellerController::class, 'debitResellerActivation']);
        Route::get('/wallets/{walletId}/transactions', [CommercialAndResellerController::class, 'getResellerTransactions']);

        // P2-01: Reseller Fund Transfers (Menu #5) — Maker-Checker Approval Workflow
        Route::prefix('fund-transfers')->group(function (): void {
            Route::post('/', [FundTransferController::class, 'initiate']);
            Route::post('/{transferId}/approve', [FundTransferController::class, 'approve']);
            Route::post('/{transferId}/reject', [FundTransferController::class, 'reject']);
            Route::get('/wallets/{walletId}', [FundTransferController::class, 'index']);
            Route::get('/tenant/{tenantId}/pending', [FundTransferController::class, 'pending']);
        });
    });

    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('self-care')->group(function (): void {
        Route::post('/promotions/apply', [CommercialAndResellerController::class, 'applyPromotion'])->middleware('permission:subscribers.view');
        Route::post('/signup', [CommercialAndResellerController::class, 'selfSignup'])->middleware('permission:subscribers.create');
    });

    // Phase 2 (P1 Batch 4): FinOps, Cashdesk POS, Omnichannel Comms, Webhooks & Executive BI — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('finops')->group(function (): void {
        Route::post('/bank-statements', [FinOpsAndBiController::class, 'uploadBankStatement'])->middleware('permission:reports.audit');
        Route::post('/bank-statement-lines/{id}/reconcile', [FinOpsAndBiController::class, 'reconcileBankLine'])->middleware('permission:reports.audit');
        Route::post('/bank-statements/{id}/auto-reconcile', [FinOpsAndBiController::class, 'autoReconcileStatement'])->middleware('permission:reports.audit');
    });

    // P0-10: Bank & Payment Reconciliation Endpoints
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('reconciliation')->group(function (): void {
        Route::post('/import-csv', [BankReconciliationController::class, 'importCsv'])->middleware('permission:reports.audit');
        Route::post('/manual-match', [BankReconciliationController::class, 'manualMatch'])->middleware('permission:reports.audit');
        Route::post('/check-duplicates', [BankReconciliationController::class, 'checkDuplicates'])->middleware('permission:reports.audit');
    });

    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('cashdesk')->group(function (): void {
        Route::post('/shifts/open', [FinOpsAndBiController::class, 'openCashShift'])->middleware('permission:invoices.create');
        Route::post('/shifts/{id}/collect', [FinOpsAndBiController::class, 'collectCashPayment'])->middleware('permission:invoices.create');
        Route::post('/shifts/{id}/close', [FinOpsAndBiController::class, 'closeCashShift'])->middleware('permission:invoices.create');
    });

    // Phase 2 Task 3: Read-only thermal receipt API payload for field/POS cash collections
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('cash-collections')->group(function (): void {
        Route::post('/submit', [CashCollectionReceiptController::class, 'submit'])->middleware('permission:invoices.create');
        Route::post('/{collectionId}/approve', [CashCollectionReceiptController::class, 'approve'])->middleware('permission:invoices.settle');
        Route::post('/{collectionId}/reject', [CashCollectionReceiptController::class, 'reject'])->middleware('permission:invoices.settle');
        Route::get('/{collectionId}/receipt', [CashCollectionReceiptController::class, 'show'])->middleware('permission:cash_collections.view');
    });

    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('notifications')->group(function (): void {
        Route::post('/whatsapp', [FinOpsAndBiController::class, 'sendWhatsApp'])->middleware('permission:subscribers.view');
        Route::post('/telegram', [FinOpsAndBiController::class, 'sendTelegram'])->middleware('permission:subscribers.view');
    });

    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('webhooks')->group(function (): void {
        Route::post('/subscriptions', [FinOpsAndBiController::class, 'createWebhookSubscription'])->middleware('permission:reports.audit');
    });
    // Webhook dispatch — Admin / SuperAdmin only
    Route::post('/webhooks/dispatch', [FinOpsAndBiController::class, 'dispatchWebhookEvent'])->middleware(['auth.token', 'throttle:api-v1', 'role:SuperAdmin,TenantAdmin']);

    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('analytics')->group(function (): void {
        Route::get('/bi-overview', [FinOpsAndBiController::class, 'getExecutiveBiOverview'])->middleware('permission:reports.audit');
    });

    // Phase 3 (P2 Batch 1): Enterprise SLA, Wholesale Carrier, 95th Percentile & VoIP — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('enterprise')->group(function (): void {
        Route::post('/circuits', [EnterpriseAndVoipController::class, 'registerCircuit'])->middleware('permission:ip_pools.manage');
        Route::post('/circuits/{id}/audit-sla', [EnterpriseAndVoipController::class, 'auditCircuitSla'])->middleware('permission:reports.audit');
        Route::post('/circuits/{id}/calculate-95th', [EnterpriseAndVoipController::class, 'calculate95thPercentile'])->middleware('permission:reports.audit');
    });
    // Public enterprise circuit sample upload (OLT/device callback)
    Route::post('/enterprise/circuits/{id}/samples', [EnterpriseAndVoipController::class, 'recordBandwidthSample'])->middleware(['auth.m2m', 'throttle:public-webhook']);

    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('wholesale')->group(function (): void {
        Route::post('/carriers', [EnterpriseAndVoipController::class, 'registerCarrier'])->middleware('permission:ip_pools.manage');
        Route::post('/carriers/{id}/tunnels', [EnterpriseAndVoipController::class, 'provisionTunnel'])->middleware('permission:ip_pools.manage');
        Route::post('/carriers/{id}/invoice', [EnterpriseAndVoipController::class, 'generateWholesaleInvoice'])->middleware('permission:invoices.create');
    });

    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('voip')->group(function (): void {
        Route::post('/trunks', [EnterpriseAndVoipController::class, 'registerSipTrunk'])->middleware('permission:ip_pools.manage');
    });
    // Public VoIP CDR ingest (switch/CDR collector callback)
    Route::post('/voip/cdrs', [EnterpriseAndVoipController::class, 'ingestVoipCdr'])->middleware(['auth.m2m', 'throttle:public-webhook']);

    // Phase 3 (P2 Batch 2): Network Intelligence, BGP/IXP, DNS Sinkhole, OTDR & AI Forecasting — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('network/bgp')->group(function (): void {
        Route::post('/peers', [NetworkAndFieldIntelligenceController::class, 'registerBgpPeer'])->middleware('permission:ip_pools.manage');
        Route::get('/ratios', [NetworkAndFieldIntelligenceController::class, 'getPeeringRatios'])->middleware('permission:metrics.view');
    });
    // Public BGP telemetry (peer router callback)
    Route::post('/network/bgp/peers/{id}/telemetry', [NetworkAndFieldIntelligenceController::class, 'recordBgpTelemetry'])->middleware(['auth.m2m', 'throttle:public-webhook']);

    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('network/dns')->group(function (): void {
        Route::post('/rules', [NetworkAndFieldIntelligenceController::class, 'addSinkholeRule'])->middleware('permission:ip_pools.manage');
        Route::get('/compliance', [NetworkAndFieldIntelligenceController::class, 'getDnsCompliance'])->middleware('permission:reports.audit');
    });
    // Public DNS query evaluation (resolver callback)
    Route::post('/network/dns/evaluate', [NetworkAndFieldIntelligenceController::class, 'evaluateDnsQuery'])->middleware(['auth.m2m', 'throttle:public-webhook']);

    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('network/otdr')->group(function (): void {
        Route::post('/analyze', [NetworkAndFieldIntelligenceController::class, 'analyzeOtdrTrace'])->middleware('permission:nas.view');
    });

    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('field-mobile')->group(function (): void {
        Route::post('/scan-qr', [NetworkAndFieldIntelligenceController::class, 'scanAssetQr'])->middleware('permission:nas.view');
        Route::post('/nearest-technician', [NetworkAndFieldIntelligenceController::class, 'findNearestTechnician'])->middleware('permission:nas.view');
        Route::post('/sync-offline', [NetworkAndFieldIntelligenceController::class, 'syncOfflineEvents'])->middleware('permission:nas.view');
    });

    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('analytics/capacity')->group(function (): void {
        Route::post('/forecast', [NetworkAndFieldIntelligenceController::class, 'forecastResource'])->middleware('permission:metrics.view');
    });

    // P2 Batch 3: High Availability, Banking Clearing, Anycast Topology & Disaster Recovery — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('clearing')->group(function (): void {
        Route::post('/batches', [HaAndBankingController::class, 'generateClearingBatch'])->middleware('permission:reports.audit');
        Route::get('/batches/{id}/export', [HaAndBankingController::class, 'exportClearingBatch'])->middleware('permission:reports.audit');
        Route::post('/batches/{id}/returns', [HaAndBankingController::class, 'processSettlementReturn'])->middleware('permission:reports.audit');
    });

    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('anycast')->group(function (): void {
        Route::post('/nodes', [HaAndBankingController::class, 'registerAnycastNode'])->middleware('permission:ip_pools.manage');
        Route::post('/nodes/{code}/drain', [HaAndBankingController::class, 'drainAnycastNode'])->middleware('permission:ip_pools.manage');
        Route::post('/nodes/{code}/announce', [HaAndBankingController::class, 'announceAnycastNode'])->middleware('permission:ip_pools.manage');
        Route::get('/status', [HaAndBankingController::class, 'getAnycastTopology'])->middleware('permission:ip_pools.view');
    });
    // Public anycast health check (anycast node callback)
    Route::post('/anycast/nodes/{code}/health', [HaAndBankingController::class, 'recordAnycastHealth'])->middleware(['auth.m2m', 'throttle:public-webhook']);

    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('dr')->group(function (): void {
        Route::post('/drills', [HaAndBankingController::class, 'executeDrill'])->middleware('permission:reports.audit');
        Route::get('/drills', [HaAndBankingController::class, 'listDrills'])->middleware('permission:reports.audit');
    });

    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('audit')->group(function (): void {
        Route::get('/verify-chain', [HaAndBankingController::class, 'verifyAuditChain'])->middleware('permission:reports.audit');
    });

    // Release 2.0 (Epic 2): SIP Signaling Bridge (FreeSWITCH ESL / Kamailio API)
    Route::prefix('sip')->group(function (): void {
        Route::post('/authorize-invite', [SipSignalingController::class, 'authorizeInvite'])->middleware(['auth.m2m', 'throttle:public-webhook']);
        Route::post('/process-bye', [SipSignalingController::class, 'processBye'])->middleware(['auth.m2m', 'throttle:public-webhook']);
        Route::post('/release-reservation', [SipSignalingController::class, 'releaseReservation'])->middleware(['auth.m2m', 'throttle:public-webhook']);
    });

    // Phase 6: Multi-Tenant Scoped & RBAC Protected Endpoints
    Route::middleware(['auth.token', 'throttle:api-v1'])->group(function (): void {
        // Subscribers (Resellers, Admins, NOC)
        // Phase 5: Bulk Subscriber Import Routes — Authenticated + RBAC
        Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('subscribers/import')->group(function (): void {
            Route::post('/', [ImportController::class, 'store'])->middleware('permission:subscribers.create');
            Route::post('/preview', [ImportController::class, 'preview'])->middleware('permission:subscribers.create');
            Route::get('/', [ImportController::class, 'index'])->middleware('permission:subscribers.view');
            Route::get('/{batchId}', [ImportController::class, 'show'])->middleware('permission:subscribers.view');
            Route::post('/{batchId}/apply', [ImportController::class, 'apply'])->middleware('permission:subscribers.create');
            Route::post('/{batchId}/rollback', [ImportController::class, 'rollback'])->middleware('permission:subscribers.delete');
        });

        Route::get('/subscribers', [SubscriberController::class, 'index'])->middleware('permission:subscribers.view');
        Route::get('/subscribers/{id}', [SubscriberController::class, 'show'])->middleware('permission:subscribers.view');
        Route::post('/subscribers', [SubscriberController::class, 'store'])->middleware('permission:subscribers.create');
        Route::put('/subscribers/{id}', [SubscriberController::class, 'update'])->middleware('permission:subscribers.update');

        // Invoices (Billing, Admins, Resellers)
        Route::get('/invoices', [InvoiceController::class, 'index'])->middleware('permission:invoices.view');
        Route::get('/invoices/{id}', [InvoiceController::class, 'show'])->middleware('permission:invoices.view');

        // IP Pools allocated to Tenant
        Route::get('/ip-pools', [IpPoolController::class, 'index'])->middleware('permission:ip_pools.view');

        // Tenants Management (SuperAdmin only)
        Route::middleware(['role:SuperAdmin', 'throttle:api-v1'])->group(function (): void {
            Route::get('/tenants', [TenantController::class, 'index']);
            Route::get('/tenants/{id}', [TenantController::class, 'show']);
        });
    });

    // P0-4: Geographic Hierarchy — Company -> Zone -> Subzone -> Branch -> Box -> Subscriber
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('geography')->group(function (): void {
        // Zones
        Route::get('/zones', [GeographicHierarchyController::class, 'indexZones'])->middleware('permission:subscribers.view');
        Route::get('/zones/{id}', [GeographicHierarchyController::class, 'showZone'])->middleware('permission:subscribers.view');
        Route::post('/zones', [GeographicHierarchyController::class, 'storeZone'])->middleware('permission:subscribers.create');
        Route::put('/zones/{id}', [GeographicHierarchyController::class, 'updateZone'])->middleware('permission:subscribers.update');
        Route::delete('/zones/{id}', [GeographicHierarchyController::class, 'destroyZone'])->middleware('permission:subscribers.delete');

        // Subzones
        Route::get('/subzones', [GeographicHierarchyController::class, 'indexSubzones'])->middleware('permission:subscribers.view');
        Route::get('/subzones/{id}', [GeographicHierarchyController::class, 'showSubzone'])->middleware('permission:subscribers.view');
        Route::post('/subzones', [GeographicHierarchyController::class, 'storeSubzone'])->middleware('permission:subscribers.create');
        Route::put('/subzones/{id}', [GeographicHierarchyController::class, 'updateSubzone'])->middleware('permission:subscribers.update');
        Route::delete('/subzones/{id}', [GeographicHierarchyController::class, 'destroySubzone'])->middleware('permission:subscribers.delete');

        // Branches
        Route::get('/branches', [GeographicHierarchyController::class, 'indexBranches'])->middleware('permission:subscribers.view');
        Route::get('/branches/{id}', [GeographicHierarchyController::class, 'showBranch'])->middleware('permission:subscribers.view');
        Route::post('/branches', [GeographicHierarchyController::class, 'storeBranch'])->middleware('permission:subscribers.create');
        Route::put('/branches/{id}', [GeographicHierarchyController::class, 'updateBranch'])->middleware('permission:subscribers.update');
        Route::delete('/branches/{id}', [GeographicHierarchyController::class, 'destroyBranch'])->middleware('permission:subscribers.delete');

        // Distribution Boxes
        Route::get('/boxes', [GeographicHierarchyController::class, 'indexBoxes'])->middleware('permission:subscribers.view');
        Route::get('/boxes/{id}', [GeographicHierarchyController::class, 'showBox'])->middleware('permission:subscribers.view');
        Route::post('/boxes', [GeographicHierarchyController::class, 'storeBox'])->middleware('permission:subscribers.create');
        Route::put('/boxes/{id}', [GeographicHierarchyController::class, 'updateBox'])->middleware('permission:subscribers.update');
        Route::delete('/boxes/{id}', [GeographicHierarchyController::class, 'destroyBox'])->middleware('permission:subscribers.delete');

        // Box port allocation / release
        Route::post('/boxes/{id}/allocate-ports', [GeographicHierarchyController::class, 'allocatePorts'])->middleware('permission:subscribers.update');
        Route::post('/boxes/{id}/release-ports', [GeographicHierarchyController::class, 'releasePorts'])->middleware('permission:subscribers.update');

        // Subscriber Move History
        Route::get('/moves', [GeographicHierarchyController::class, 'indexMoves'])->middleware('permission:subscribers.view');
        Route::get('/moves/{id}', [GeographicHierarchyController::class, 'showMove'])->middleware('permission:subscribers.view');
        Route::post('/moves', [GeographicHierarchyController::class, 'storeMove'])->middleware('permission:subscribers.create');
        Route::post('/moves/{id}/approve', [GeographicHierarchyController::class, 'approveMove'])->middleware('permission:subscribers.update');
        Route::post('/moves/{id}/complete', [GeographicHierarchyController::class, 'completeMove'])->middleware('permission:subscribers.update');
        Route::post('/moves/{id}/cancel', [GeographicHierarchyController::class, 'cancelMove'])->middleware('permission:subscribers.update');

        // Subscriber location (read-only view of a subscriber's place in the hierarchy)
        Route::get('/subscribers/{id}', [GeographicHierarchyController::class, 'showSubscriber'])->middleware('permission:subscribers.view');

        // Subscriber relocation (apply an approved move)
        Route::post('/subscribers/{subscriberId}/relocate', [GeographicHierarchyController::class, 'relocateSubscriber'])->middleware('permission:subscribers.update');
    });

    // Phase 7 (P1): Multi-Field Customer Search Endpoints — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1', 'permission:subscribers.view'])->prefix('customer-search')->group(function (): void {
        Route::get('/', [SubscriberSearchController::class, 'search']);
        Route::get('/suggestions', [SubscriberSearchController::class, 'suggestions']);
    });

    // Geography-aware search endpoints
    Route::middleware(['auth.token', 'throttle:api-v1', 'permission:subscribers.view'])->prefix('search-by-location/{locationLevel}/{locationId}')->group(function (): void {
        Route::get('/', [SubscriberSearchController::class, 'searchByLocation']);
    });

    // Release 2.2: Mobile Self-Care & Push Notification Gateway Endpoints — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('mobile')->group(function (): void {
        Route::get('/profile', [MobileSelfCareController::class, 'profile'])->middleware('permission:subscribers.view');
        Route::get('/usage', [MobileSelfCareController::class, 'usage'])->middleware('permission:subscribers.view');
        Route::get('/invoices', [MobileSelfCareController::class, 'invoices'])->middleware('permission:invoices.view');
        Route::post('/diagnose', [MobileSelfCareController::class, 'diagnose'])->middleware('permission:subscribers.view');
        Route::post('/boost', [MobileSelfCareController::class, 'boost'])->middleware('permission:subscribers.update');
        Route::post('/devices/register', [MobileSelfCareController::class, 'registerDevice'])->middleware('permission:subscribers.update');
        Route::get('/notifications', [MobileSelfCareController::class, 'notifications'])->middleware('permission:subscribers.view');

        // Self-Care Client URL Aliases
        Route::prefix('selfcare')->group(function (): void {
            Route::get('/dashboard', [MobileSelfCareController::class, 'profile'])->middleware('permission:subscribers.view');
            Route::get('/usage', [MobileSelfCareController::class, 'usage'])->middleware('permission:subscribers.view');
            Route::get('/optical-diagnostics', [MobileSelfCareController::class, 'diagnose'])->middleware('permission:subscribers.view');
            Route::post('/speed-boost', [MobileSelfCareController::class, 'boost'])->middleware('permission:subscribers.update');
            Route::post('/device/register', [MobileSelfCareController::class, 'registerDevice'])->middleware('permission:subscribers.update');
        });
    });

    // P0-11: HRM & Payroll (Menu #8) — Authenticated + RBAC.
    // SalaryStructure & Payroll are confidential: only billing roles may access,
    // so technicians (NocEngineer, ResellerAgent) receive 403 on these endpoints.
    Route::middleware(['auth.token', 'throttle:api-v1'])->group(function (): void {
        // Employees (basic info only — salary/compensation never exposed here)
        Route::get('/employees', [EmployeeController::class, 'index'])->middleware('permission:employees.view');
        Route::post('/employees', [EmployeeController::class, 'store'])->middleware('permission:employees.create');
        Route::get('/employees/{id}', [EmployeeController::class, 'show'])->middleware('permission:employees.view');
        Route::put('/employees/{id}', [EmployeeController::class, 'update'])->middleware('permission:employees.update');
        Route::delete('/employees/{id}', [EmployeeController::class, 'destroy'])->middleware('permission:employees.delete');

        // Designations
        Route::get('/designations', [DesignationController::class, 'index'])->middleware('permission:designations.view');
        Route::post('/designations', [DesignationController::class, 'store'])->middleware('permission:designations.create');
        Route::get('/designations/{id}', [DesignationController::class, 'show'])->middleware('permission:designations.view');
        Route::put('/designations/{id}', [DesignationController::class, 'update'])->middleware('permission:designations.update');
        Route::delete('/designations/{id}', [DesignationController::class, 'destroy'])->middleware('permission:designations.delete');

        // Employee Departments
        Route::get('/employee-departments', [EmployeeDepartmentController::class, 'index'])->middleware('permission:employee_departments.view');
        Route::post('/employee-departments', [EmployeeDepartmentController::class, 'store'])->middleware('permission:employee_departments.create');
        Route::get('/employee-departments/{id}', [EmployeeDepartmentController::class, 'show'])->middleware('permission:employee_departments.view');
        Route::put('/employee-departments/{id}', [EmployeeDepartmentController::class, 'update'])->middleware('permission:employee_departments.update');
        Route::delete('/employee-departments/{id}', [EmployeeDepartmentController::class, 'destroy'])->middleware('permission:employee_departments.delete');

        // Attendance
        Route::get('/attendances', [AttendanceController::class, 'index'])->middleware('permission:attendance.view');
        Route::post('/attendances', [AttendanceController::class, 'store'])->middleware('permission:attendance.create');
        Route::get('/attendances/{id}', [AttendanceController::class, 'show'])->middleware('permission:attendance.view');
        Route::put('/attendances/{id}', [AttendanceController::class, 'update'])->middleware('permission:attendance.update');
        Route::delete('/attendances/{id}', [AttendanceController::class, 'destroy'])->middleware('permission:attendance.delete');

        // Leaves
        Route::get('/leaves', [LeaveController::class, 'index'])->middleware('permission:leaves.view');
        Route::post('/leaves', [LeaveController::class, 'store'])->middleware('permission:leaves.create');
        Route::get('/leaves/{id}', [LeaveController::class, 'show'])->middleware('permission:leaves.view');
        Route::put('/leaves/{id}', [LeaveController::class, 'update'])->middleware('permission:leaves.update');
        Route::delete('/leaves/{id}', [LeaveController::class, 'destroy'])->middleware('permission:leaves.delete');

        // Salary Structures — CONFIDENTIAL (billing roles only)
        Route::get('/salary-structures', [SalaryStructureController::class, 'index'])->middleware('permission:salary_structures.view');
        Route::post('/salary-structures', [SalaryStructureController::class, 'store'])->middleware('permission:salary_structures.create');
        Route::get('/salary-structures/{id}', [SalaryStructureController::class, 'show'])->middleware('permission:salary_structures.view');
        Route::put('/salary-structures/{id}', [SalaryStructureController::class, 'update'])->middleware('permission:salary_structures.update');
        Route::delete('/salary-structures/{id}', [SalaryStructureController::class, 'destroy'])->middleware('permission:salary_structures.delete');

        // Payroll — CONFIDENTIAL (billing roles only)
        Route::get('/payrolls', [PayrollController::class, 'index'])->middleware('permission:payrolls.view');
        Route::post('/payrolls', [PayrollController::class, 'store'])->middleware('permission:payrolls.create');
        Route::get('/payrolls/{id}', [PayrollController::class, 'show'])->middleware('permission:payrolls.view');
        Route::put('/payrolls/{id}', [PayrollController::class, 'update'])->middleware('permission:payrolls.update');
        Route::delete('/payrolls/{id}', [PayrollController::class, 'destroy'])->middleware('permission:payrolls.delete');
    });

    // P0-12: Loan, Advance & Agent Management (Menus #6 & #7)
    Route::middleware(['auth.token', 'throttle:api-v1'])->group(function (): void {
        // Employee Loans
        Route::get('/employee-loans', [EmployeeLoanController::class, 'index'])->middleware('permission:employee_loans.view');
        Route::post('/employee-loans', [EmployeeLoanController::class, 'store'])->middleware('permission:employee_loans.create');
        Route::get('/employee-loans/{id}', [EmployeeLoanController::class, 'show'])->middleware('permission:employee_loans.view');
        Route::put('/employee-loans/{id}', [EmployeeLoanController::class, 'update'])->middleware('permission:employee_loans.update');
        Route::delete('/employee-loans/{id}', [EmployeeLoanController::class, 'destroy'])->middleware('permission:employee_loans.delete');

        // Employee Advances
        Route::get('/employee-advances', [EmployeeAdvanceController::class, 'index'])->middleware('permission:employee_advances.view');
        Route::post('/employee-advances', [EmployeeAdvanceController::class, 'store'])->middleware('permission:employee_advances.create');
        Route::get('/employee-advances/{id}', [EmployeeAdvanceController::class, 'show'])->middleware('permission:employee_advances.view');
        Route::put('/employee-advances/{id}', [EmployeeAdvanceController::class, 'update'])->middleware('permission:employee_advances.update');
        Route::delete('/employee-advances/{id}', [EmployeeAdvanceController::class, 'destroy'])->middleware('permission:employee_advances.delete');

        // Agents
        Route::get('/agents', [AgentController::class, 'index'])->middleware('permission:agents.view');
        Route::post('/agents', [AgentController::class, 'store'])->middleware('permission:agents.create');
        Route::get('/agents/{id}', [AgentController::class, 'show'])->middleware('permission:agents.view');
        Route::put('/agents/{id}', [AgentController::class, 'update'])->middleware('permission:agents.update');
        Route::delete('/agents/{id}', [AgentController::class, 'destroy'])->middleware('permission:agents.delete');

        // Agent Commissions
        Route::get('/agent-commissions', [AgentCommissionController::class, 'index'])->middleware('permission:agent_commissions.view');
        Route::post('/agent-commissions', [AgentCommissionController::class, 'store'])->middleware('permission:agent_commissions.create');
        Route::get('/agent-commissions/{id}', [AgentCommissionController::class, 'show'])->middleware('permission:agent_commissions.view');
        Route::put('/agent-commissions/{id}', [AgentCommissionController::class, 'update'])->middleware('permission:agent_commissions.update');
        Route::delete('/agent-commissions/{id}', [AgentCommissionController::class, 'destroy'])->middleware('permission:agent_commissions.delete');
    });

    // Release 2.3: Tier-1 AI Autonomous Support Bot (WhatsApp & Web Copilot) — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1', 'permission:subscribers.view'])->prefix('support/bot')->group(function (): void {
        Route::post('/query', [SupportBotController::class, 'query'])->middleware('throttle:ai-endpoints');
    });
    // Public support bot WhatsApp webhook
    Route::match(['get', 'post'], '/support/bot/webhook', [SupportBotController::class, 'whatsappWebhook'])->middleware('throttle:public-webhook');

    // Phase 2: SMS Delivery Routes — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('sms')->group(function (): void {
        Route::post('/send', [SmsSendController::class, 'send'])->middleware('permission:subscribers.view');
        Route::get('/status/{smsDeliveryId}', [SmsSendController::class, 'status'])->middleware('permission:subscribers.view');
        Route::post('/retry/{smsDeliveryId}', [SmsSendController::class, 'retry'])->middleware('permission:subscribers.view');
        Route::get('/failed', [SmsSendController::class, 'failed'])->middleware('permission:subscribers.view');
    });

    // Phase 3: Notification Management Routes — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('notifications')->group(function (): void {
        Route::get('/templates', [NotificationController::class, 'templatesIndex'])->middleware('permission:subscribers.view');
        Route::post('/templates', [NotificationController::class, 'templatesStore'])->middleware('permission:subscribers.view');
        Route::delete('/templates/{channel}/{code}', [NotificationController::class, 'templatesDestroy'])->middleware('permission:subscribers.view');
        Route::get('/preferences/{subscriberId}', [NotificationController::class, 'preferencesIndex'])->middleware('permission:subscribers.view');
        Route::post('/preferences', [NotificationController::class, 'preferencesStore'])->middleware('permission:subscribers.view');
        Route::get('/preferences/{subscriberId}/channels', [NotificationController::class, 'availableChannels'])->middleware('permission:subscribers.view');
    });

    // Phase 4: Network Sync History & Retry Routes — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('network/sync')->group(function (): void {
        Route::get('/', [NetworkSyncController::class, 'index'])->middleware('permission:nas.view');
        Route::post('/', [NetworkSyncController::class, 'store'])->middleware('permission:nas.manage');
        Route::get('/{syncId}', [NetworkSyncController::class, 'show'])->middleware('permission:nas.view');
        Route::post('/{syncId}/retry', [NetworkSyncController::class, 'retry'])->middleware('permission:nas.manage');
        Route::get('/statistics', [NetworkSyncController::class, 'statistics'])->middleware('permission:nas.view');
        Route::get('/retryable', [NetworkSyncController::class, 'retryable'])->middleware('permission:nas.view');
    });

    // Phase 6: Reseller Profitability & Commission Report Routes — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('reseller')->group(function (): void {
        Route::get('/profitability/{walletId}', [CommercialAndResellerController::class, 'getResellerProfitability'])->middleware('permission:reports.reseller');
        Route::get('/profitability/{walletId}/commission-by-subscriber', [CommercialAndResellerController::class, 'getResellerCommissionBySubscriber'])->middleware('permission:reports.reseller');
        Route::get('/profitability/{walletId}/monthly-trend', [CommercialAndResellerController::class, 'getResellerMonthlyTrend'])->middleware('permission:reports.reseller');
        Route::get('/profitability/all', [CommercialAndResellerController::class, 'getAllResellerProfitability'])->middleware('permission:reports.reseller');
    });

    // Phase 7: White-label Branding Routes — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('branding')->group(function (): void {
        Route::get('/', [BrandingController::class, 'show'])->middleware('permission:subscribers.view');
        Route::put('/', [BrandingController::class, 'update'])->middleware('permission:subscribers.view');
    });

    // Phase 9 / P2-11: Multi-region Visibility & Monitoring Routes — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('regions')->group(function (): void {
        Route::get('/', [RegionController::class, 'index'])->middleware('permission:subscribers.view');
        Route::post('/snapshots', [RegionController::class, 'captureSnapshot'])->middleware('permission:nas.manage');
        Route::get('/snapshots', [RegionController::class, 'listSnapshots'])->middleware('permission:nas.view');
        Route::get('/alerts', [RegionController::class, 'listAlerts'])->middleware('permission:nas.view');
        Route::post('/alerts/{alertId}/acknowledge', [RegionController::class, 'acknowledgeAlert'])->middleware('permission:nas.manage');
        Route::post('/alerts/auto-resolve', [RegionController::class, 'autoResolveAlerts'])->middleware('permission:nas.manage');
        Route::post('/incidents', [RegionController::class, 'createIncident'])->middleware('permission:nas.manage');
        Route::get('/incidents', [RegionController::class, 'listIncidents'])->middleware('permission:nas.view');
        Route::put('/incidents/{incidentId}', [RegionController::class, 'updateIncident'])->middleware('permission:nas.manage');
        Route::post('/forecasts', [RegionController::class, 'generateForecast'])->middleware('permission:metrics.view');
        Route::get('/forecasts', [RegionController::class, 'listForecasts'])->middleware('permission:metrics.view');
        Route::get('/dashboard', [RegionController::class, 'dashboard'])->middleware('permission:reports.audit');
        Route::get('/{code}', [RegionController::class, 'show'])->middleware('permission:subscribers.view');
    });

    // P2-3: Fault Correlation & Root Cause Analysis — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('fault-correlation')->group(function (): void {
        Route::post('/', [FaultCorrelationController::class, 'store'])->middleware('permission:nas.manage');
        Route::get('/', [FaultCorrelationController::class, 'index'])->middleware('permission:nas.view');
        Route::get('/{correlationId}', [FaultCorrelationController::class, 'show'])->middleware('permission:nas.view');
        Route::put('/{correlationId}/status', [FaultCorrelationController::class, 'updateStatus'])->middleware('permission:nas.manage');
        Route::post('/evaluate-rules', [FaultCorrelationController::class, 'evaluateRules'])->middleware('permission:nas.view');
    });

    // P2-5: Vendor Certification Center — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('vendor-cert')->group(function (): void {
        Route::post('/certifications', [VendorCertCenterController::class, 'registerCertification'])->middleware('permission:vendors.manage');
        Route::post('/assessments', [VendorCertCenterController::class, 'assessCompliance'])->middleware('permission:vendors.manage');
        Route::post('/audits', [VendorCertCenterController::class, 'recordAudit'])->middleware('permission:vendors.manage');
        Route::post('/scorecards', [VendorCertCenterController::class, 'createScorecard'])->middleware('permission:vendors.manage');
        Route::get('/expiring', [VendorCertCenterController::class, 'expiring'])->middleware('permission:vendors.view');
        Route::get('/dashboard/{vendorId}', [VendorCertCenterController::class, 'dashboard'])->middleware('permission:vendors.view');
    });

    // P2-6: SaaS Subscription Management — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('saas')->group(function (): void {
        Route::post('/plans', [SaasSubscriptionController::class, 'storePlan'])->middleware('permission:subscribers.create');
        Route::get('/plans', [SaasSubscriptionController::class, 'indexPlans'])->middleware('permission:subscribers.view');
        Route::post('/subscriptions', [SaasSubscriptionController::class, 'subscribe'])->middleware('permission:subscribers.create');
        Route::post('/subscriptions/{subscriptionId}/usage', [SaasSubscriptionController::class, 'recordUsage'])->middleware('permission:subscribers.update');
        Route::post('/subscriptions/{subscriptionId}/invoice', [SaasSubscriptionController::class, 'generateInvoice'])->middleware('permission:invoices.create');
        Route::post('/subscriptions/{subscriptionId}/cancel', [SaasSubscriptionController::class, 'cancel'])->middleware('permission:subscribers.update');
        Route::get('/subscriptions/{subscriptionId}/usage-report', [SaasSubscriptionController::class, 'usageReport'])->middleware('permission:subscribers.view');
    });

    // P2-8: Fraud Detection — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('fraud')->group(function (): void {
        Route::post('/evaluate-risk', [FraudDetectionController::class, 'evaluateRisk'])->middleware('permission:subscribers.view');
        Route::post('/cases', [FraudDetectionController::class, 'createCase'])->middleware('permission:subscribers.create');
        Route::get('/cases', [FraudDetectionController::class, 'indexCases'])->middleware('permission:subscribers.view');
        Route::put('/cases/{caseId}/resolve', [FraudDetectionController::class, 'resolveCase'])->middleware('permission:subscribers.update');
        Route::post('/velocity-checks', [FraudDetectionController::class, 'recordVelocityCheck'])->middleware('permission:subscribers.update');
    });

    // P2-9: Credit-Risk Monitoring — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('credit-risk')->group(function (): void {
        Route::post('/score', [CreditRiskController::class, 'calculateScore'])->middleware('permission:subscribers.view');
        Route::get('/profile/{subscriberId}', [CreditRiskController::class, 'profile'])->middleware('permission:subscribers.view');
        Route::post('/alerts', [CreditRiskController::class, 'createAlert'])->middleware('permission:subscribers.create');
        Route::post('/alerts/{alertId}/acknowledge', [CreditRiskController::class, 'acknowledgeAlert'])->middleware('permission:subscribers.update');
        Route::post('/payment-behavior', [CreditRiskController::class, 'recordPaymentBehavior'])->middleware('permission:subscribers.update');
        Route::post('/strategies', [CreditRiskController::class, 'setStrategy'])->middleware('permission:subscribers.manage');
        Route::get('/strategies', [CreditRiskController::class, 'strategies'])->middleware('permission:subscribers.view');
    });

    // P2-10: Financial Anomaly Detection — Authenticated + RBAC
    Route::middleware(['auth.token', 'throttle:api-v1'])->prefix('financial-anomaly')->group(function (): void {
        Route::post('/rules', [FinancialAnomalyController::class, 'createRule'])->middleware('permission:reports.audit');
        Route::post('/detect', [FinancialAnomalyController::class, 'detect'])->middleware('permission:reports.audit');
        Route::post('/anomalies', [FinancialAnomalyController::class, 'recordAnomaly'])->middleware('permission:reports.audit');
        Route::put('/anomalies/{anomalyId}/investigate', [FinancialAnomalyController::class, 'investigate'])->middleware('permission:reports.audit');
        Route::post('/leakage', [FinancialAnomalyController::class, 'trackLeakage'])->middleware('permission:reports.audit');
        Route::post('/reconciliation-gaps', [FinancialAnomalyController::class, 'reconcileGap'])->middleware('permission:reports.audit');
        Route::get('/anomalies', [FinancialAnomalyController::class, 'indexAnomalies'])->middleware('permission:reports.audit');
    });
});
