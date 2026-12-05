<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\AiCopilotController;
use App\Http\Controllers\Api\V1\BillingLifecycleController;
use App\Http\Controllers\Api\V1\CardPaymentController;
use App\Http\Controllers\Api\V1\CommercialAndResellerController;
use App\Http\Controllers\Api\V1\EnterpriseAndVoipController;
use App\Http\Controllers\Api\V1\FieldAndCpeController;
use App\Http\Controllers\Api\V1\FinOpsAndBiController;
use App\Http\Controllers\Api\V1\HaAndBankingController;
use App\Http\Controllers\Api\V1\HelpdeskController;
use App\Http\Controllers\Api\V1\HotspotVoucherController;
use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\IpdrController;
use App\Http\Controllers\Api\V1\IpPoolController;
use App\Http\Controllers\Api\V1\MetricsController;
use App\Http\Controllers\Api\V1\MfsWebhookController;
use App\Http\Controllers\Api\V1\MobileSelfCareController;
use App\Http\Controllers\Api\V1\NetworkAndFieldIntelligenceController;
use App\Http\Controllers\Api\V1\NetworkOperationsController;
use App\Http\Controllers\Api\V1\SipSignalingController;
use App\Http\Controllers\Api\V1\SslCommerzWebhookController;
use App\Http\Controllers\Api\V1\SubscriberController;
use App\Http\Controllers\Api\V1\SupportBotController;
use App\Http\Controllers\Api\V1\TenantController;
use App\Http\Controllers\Api\V1\TrafficAndAaaController;
use App\Http\Controllers\AuditTrackerController;
use App\Http\Controllers\Portal\PortalDashboardController;
use App\Http\Middleware\VerifyMfsReplayProtection;
use App\Jobs\ExpireOverdueSubscribersJob;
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
    Route::get('/gemini/audit-tracker', [AuditTrackerController::class, 'api'])->middleware('throttle:public-api');

    // Fiber Prism Subscriber Portal Live Telemetry
    Route::get('/portal/status', [PortalDashboardController::class, 'status'])->middleware('throttle:public-api');

    // Phase 4: Prometheus SLA Scrape Endpoint
    Route::get('/metrics', [MetricsController::class, 'metrics'])->middleware('throttle:public-api');

    // MFS Fintech Webhooks (HMAC-SHA256 + Redis SETNX Nonce & Idempotency)
    Route::middleware([VerifyMfsReplayProtection::class, 'throttle:mfs-webhook'])->group(function (): void {
        Route::post('/webhooks/bkash', [MfsWebhookController::class, 'handleBkash']);
        Route::post('/webhooks/nagad', [MfsWebhookController::class, 'handleNagad']);
    });

    // Cloud Scheduler 00:01 AM Dhaka Expiry Job
    Route::post('/jobs/expire-overdue', function () {
        ExpireOverdueSubscribersJob::dispatch();

        return response()->json(['status' => 'queued']);
    })->middleware('throttle:auth-endpoints');

    // Gemini API NOC Copilot
    Route::post('/ai/diagnose', [AiCopilotController::class, 'diagnose'])->middleware('throttle:ai-endpoints');

    // Release 2.0 (Epic 1): Wi-Fi Hotspot Voucher Management Endpoints
    Route::prefix('hotspot')->group(function (): void {
        Route::get('/profiles', [HotspotVoucherController::class, 'indexProfiles'])->middleware('throttle:public-api');
        Route::post('/profiles', [HotspotVoucherController::class, 'createProfile'])->middleware('throttle:auth-endpoints');
        Route::post('/vouchers/generate', [HotspotVoucherController::class, 'generateBatch'])->middleware('throttle:auth-endpoints');
        Route::get('/vouchers/{code}', [HotspotVoucherController::class, 'getVoucher'])->middleware('throttle:public-api');
        Route::get('/vouchers/{code}/receipt', [HotspotVoucherController::class, 'renderReceipt'])->middleware('throttle:public-api');
        Route::post('/vouchers/auth-verify', [HotspotVoucherController::class, 'authVerify'])->middleware('throttle:public-webhook');
        Route::post('/vouchers/{code}/consume', [HotspotVoucherController::class, 'consumeQuota'])->middleware('throttle:public-webhook');
        Route::get('/portal', [CommercialAndResellerController::class, 'renderCaptivePortal'])->middleware('throttle:public-api');
        Route::get('/wispr', [CommercialAndResellerController::class, 'getWisprXml'])->middleware('throttle:public-api');
        Route::post('/login', [CommercialAndResellerController::class, 'authenticateVoucher'])->middleware('throttle:auth-endpoints');
    });

    // Release 2.0 (Epic 3): ClickHouse BTRC 2-Year IPDR Telemetry Endpoints
    Route::prefix('ipdr')->group(function (): void {
        Route::get('/status', [IpdrController::class, 'status'])->middleware('throttle:public-api');
        Route::post('/ingest', [IpdrController::class, 'ingest'])->middleware('throttle:public-webhook');
        Route::get('/search', [IpdrController::class, 'search'])->middleware('throttle:public-api');
    });

    // P0: Billing Lifecycle (Pro-Rata, Credit Notes, Refunds & Dunning)
    Route::prefix('billing')->group(function (): void {
        Route::post('/plan-change/calculate', [BillingLifecycleController::class, 'calculatePlanChange'])->middleware('throttle:auth-endpoints');
        Route::post('/plan-change/apply', [BillingLifecycleController::class, 'applyPlanChange'])->middleware('throttle:auth-endpoints');
        Route::post('/invoices/{id}/credit-note', [BillingLifecycleController::class, 'issueCreditNote'])->middleware('throttle:auth-endpoints');
        Route::post('/invoices/{id}/void', [BillingLifecycleController::class, 'voidInvoice'])->middleware('throttle:auth-endpoints');
        Route::post('/payments/{id}/refund', [BillingLifecycleController::class, 'processRefund'])->middleware('throttle:auth-endpoints');
        Route::post('/dunning/process', [BillingLifecycleController::class, 'processDunning'])->middleware('throttle:auth-endpoints');
        Route::post('/subscribers/{id}/vacation-mode', [BillingLifecycleController::class, 'setVacationMode'])->middleware('throttle:auth-endpoints');
    });

    // P0-7: Universal Card Payment Gateway Endpoints
    Route::prefix('payments/card')->group(function (): void {
        Route::post('/initiate', [CardPaymentController::class, 'initiate'])->middleware('throttle:auth-endpoints');
        Route::post('/sslcommerz/ipn', [SslCommerzWebhookController::class, 'ipn'])->middleware('throttle:public-webhook');
        Route::post('/stripe/webhook', [CardPaymentController::class, 'handleStripeWebhook'])->middleware('throttle:public-webhook');
    });
    Route::post('/webhooks/sslcommerz/ipn', [SslCommerzWebhookController::class, 'ipn'])->middleware('throttle:public-webhook');

    // P0-9 to P0-12: Network Operations, MikroTik, OLT, Polling & IPAM
    Route::prefix('network')->group(function (): void {
        Route::get('/mikrotik/sessions', [NetworkOperationsController::class, 'getMikrotikSessions'])->middleware('throttle:auth-endpoints');
        Route::post('/mikrotik/backup', [NetworkOperationsController::class, 'triggerMikrotikBackup'])->middleware('throttle:auth-endpoints');
        Route::get('/olts/{id}/autofind', [NetworkOperationsController::class, 'discoverOlts'])->middleware('throttle:auth-endpoints');
        Route::post('/olts/{id}/provision', [NetworkOperationsController::class, 'provisionOnu'])->middleware('throttle:auth-endpoints');
        Route::get('/devices/poll', [NetworkOperationsController::class, 'pollDevices'])->middleware('throttle:public-webhook');
        Route::get('/ipam/split', [NetworkOperationsController::class, 'splitSubnet'])->middleware('throttle:auth-endpoints');
        Route::get('/ipam/abuse-lookup', [NetworkOperationsController::class, 'lookupAbuse'])->middleware('throttle:auth-endpoints');
    });

    // P0-13: Helpdesk Ticketing Endpoints
    Route::prefix('helpdesk')->group(function (): void {
        Route::get('/tickets', [HelpdeskController::class, 'index'])->middleware('throttle:auth-endpoints');
        Route::post('/tickets', [HelpdeskController::class, 'store'])->middleware('throttle:auth-endpoints');
        Route::get('/tickets/{id}', [HelpdeskController::class, 'show'])->middleware('throttle:auth-endpoints');
        Route::post('/tickets/{id}/comments', [HelpdeskController::class, 'addComment'])->middleware('throttle:auth-endpoints');
        Route::post('/tickets/{id}/resolve', [HelpdeskController::class, 'resolve'])->middleware('throttle:auth-endpoints');
        Route::get('/canned-replies', [HelpdeskController::class, 'cannedReplies'])->middleware('throttle:auth-endpoints');
    });

    // Phase 2 (P1 Batch 1): AAA, Traffic & Bandwidth Engineering Endpoints
    Route::prefix('traffic')->group(function (): void {
        Route::post('/fup/check', [TrafficAndAaaController::class, 'checkFup'])->middleware('throttle:auth-endpoints');
        Route::post('/fup/topup', [TrafficAndAaaController::class, 'purchaseTopup'])->middleware('throttle:auth-endpoints');
        Route::post('/time-of-day/evaluate', [TrafficAndAaaController::class, 'evaluateTimeOfDayBoost'])->middleware('throttle:auth-endpoints');
        Route::post('/vsa/format', [TrafficAndAaaController::class, 'formatVendorVsa'])->middleware('throttle:auth-endpoints');
        Route::post('/netflow/ingest', [TrafficAndAaaController::class, 'ingestNetflow'])->middleware('throttle:public-webhook');
        Route::get('/netflow/breakdown', [TrafficAndAaaController::class, 'getTrafficBreakdown'])->middleware('throttle:public-api');
        Route::post('/cgnat/allocate', [TrafficAndAaaController::class, 'allocateCgnat'])->middleware('throttle:auth-endpoints');
        Route::get('/cgnat/correlate', [TrafficAndAaaController::class, 'correlateCgnat'])->middleware('throttle:auth-endpoints');
    });

    // Phase 2 (P1 Batch 2): CPE Management & TR-069 Endpoints
    Route::prefix('cpe')->group(function (): void {
        Route::post('/reboot', [FieldAndCpeController::class, 'rebootCpe'])->middleware('throttle:auth-endpoints');
        Route::post('/wifi', [FieldAndCpeController::class, 'configureWifi'])->middleware('throttle:auth-endpoints');
        Route::post('/pppoe', [FieldAndCpeController::class, 'provisionWanPppoe'])->middleware('throttle:auth-endpoints');
        Route::post('/alarms/event', [FieldAndCpeController::class, 'handleAlarmEvent'])->middleware('throttle:public-webhook');
        Route::get('/alarms/active', [FieldAndCpeController::class, 'getActiveAlarms'])->middleware('throttle:public-api');
        Route::post('/alarms/suppress', [FieldAndCpeController::class, 'suppressAlarms'])->middleware('throttle:auth-endpoints');
        Route::post('/alarms/{id}/resolve', [FieldAndCpeController::class, 'resolveParentAlarm'])->middleware('throttle:auth-endpoints');
    });

    // Phase 2 (P1 Batch 2): Field Workforce & Inventory Endpoints
    Route::prefix('field-ops')->group(function (): void {
        Route::post('/technicians', [FieldAndCpeController::class, 'registerTechnician'])->middleware('throttle:auth-endpoints');
        Route::post('/technicians/{id}/location', [FieldAndCpeController::class, 'updateTechnicianLocation'])->middleware('throttle:auth-endpoints');
        Route::post('/work-orders', [FieldAndCpeController::class, 'createWorkOrder'])->middleware('throttle:auth-endpoints');
        Route::post('/work-orders/{id}/assign', [FieldAndCpeController::class, 'assignWorkOrder'])->middleware('throttle:auth-endpoints');
        Route::post('/work-orders/{id}/complete', [FieldAndCpeController::class, 'completeWorkOrder'])->middleware('throttle:auth-endpoints');
        Route::post('/inventory/warehouses', [FieldAndCpeController::class, 'createWarehouse'])->middleware('throttle:auth-endpoints');
        Route::post('/inventory/items', [FieldAndCpeController::class, 'receiveItem'])->middleware('throttle:auth-endpoints');
        Route::post('/inventory/items/{id}/assign', [FieldAndCpeController::class, 'assignItemToSubscriber'])->middleware('throttle:auth-endpoints');
        Route::post('/inventory/items/{id}/return', [FieldAndCpeController::class, 'returnItemToWarehouse'])->middleware('throttle:auth-endpoints');
        Route::get('/inventory/warehouses/{id}/stock', [FieldAndCpeController::class, 'getWarehouseStock'])->middleware('throttle:public-api');
    });

    // Phase 2 (P1 Batch 3): Commercial CRM, eKYC, Reseller & Self-Signup Endpoints
    Route::prefix('crm')->group(function (): void {
        Route::post('/leads', [CommercialAndResellerController::class, 'createLead'])->middleware('throttle:auth-endpoints');
        Route::post('/leads/{id}/feasibility', [CommercialAndResellerController::class, 'checkFeasibility'])->middleware('throttle:auth-endpoints');
        Route::post('/leads/{id}/quote', [CommercialAndResellerController::class, 'generateQuote'])->middleware('throttle:auth-endpoints');
        Route::post('/leads/{id}/convert', [CommercialAndResellerController::class, 'convertLead'])->middleware('throttle:auth-endpoints');
    });

    Route::prefix('compliance/ecaf')->group(function (): void {
        Route::post('/', [CommercialAndResellerController::class, 'submitEcaf'])->middleware('throttle:auth-endpoints');
        Route::post('/{id}/verify', [CommercialAndResellerController::class, 'verifyEcaf'])->middleware('throttle:auth-endpoints');
        Route::get('/{id}/export', [CommercialAndResellerController::class, 'exportBtrcAudit'])->middleware('throttle:auth-endpoints');
    });

    Route::prefix('reseller')->group(function (): void {
        Route::get('/wallets/{resellerId}', [CommercialAndResellerController::class, 'getResellerWallet'])->middleware('throttle:auth-endpoints');
        Route::post('/wallets/{walletId}/topup', [CommercialAndResellerController::class, 'topupResellerWallet'])->middleware('throttle:auth-endpoints');
        Route::post('/wallets/{walletId}/activate', [CommercialAndResellerController::class, 'debitResellerActivation'])->middleware('throttle:auth-endpoints');
        Route::get('/wallets/{walletId}/transactions', [CommercialAndResellerController::class, 'getResellerTransactions'])->middleware('throttle:auth-endpoints');
    });

    Route::prefix('self-care')->group(function (): void {
        Route::post('/promotions/apply', [CommercialAndResellerController::class, 'applyPromotion'])->middleware('throttle:auth-endpoints');
        Route::post('/signup', [CommercialAndResellerController::class, 'selfSignup'])->middleware('throttle:auth-endpoints');
    });

    // Phase 2 (P1 Batch 4): FinOps, Cashdesk POS, Omnichannel Comms, Webhooks & Executive BI
    Route::prefix('finops')->group(function (): void {
        Route::post('/bank-statements', [FinOpsAndBiController::class, 'uploadBankStatement'])->middleware('throttle:auth-endpoints');
        Route::post('/bank-statement-lines/{id}/reconcile', [FinOpsAndBiController::class, 'reconcileBankLine'])->middleware('throttle:auth-endpoints');
        Route::post('/bank-statements/{id}/auto-reconcile', [FinOpsAndBiController::class, 'autoReconcileStatement'])->middleware('throttle:auth-endpoints');
    });

    Route::prefix('cashdesk')->group(function (): void {
        Route::post('/shifts/open', [FinOpsAndBiController::class, 'openCashShift'])->middleware('throttle:auth-endpoints');
        Route::post('/shifts/{id}/collect', [FinOpsAndBiController::class, 'collectCashPayment'])->middleware('throttle:auth-endpoints');
        Route::post('/shifts/{id}/close', [FinOpsAndBiController::class, 'closeCashShift'])->middleware('throttle:auth-endpoints');
    });

    Route::prefix('notifications')->group(function (): void {
        Route::post('/whatsapp', [FinOpsAndBiController::class, 'sendWhatsApp'])->middleware('throttle:auth-endpoints');
        Route::post('/telegram', [FinOpsAndBiController::class, 'sendTelegram'])->middleware('throttle:auth-endpoints');
    });

    Route::prefix('webhooks')->group(function (): void {
        Route::post('/subscriptions', [FinOpsAndBiController::class, 'createWebhookSubscription'])->middleware('throttle:auth-endpoints');
        Route::post('/dispatch', [FinOpsAndBiController::class, 'dispatchWebhookEvent'])->middleware('throttle:public-webhook');
    });

    Route::prefix('analytics')->group(function (): void {
        Route::get('/bi-overview', [FinOpsAndBiController::class, 'getExecutiveBiOverview'])->middleware('throttle:auth-endpoints');
    });

    // Phase 3 (P2 Batch 1): Enterprise SLA, Wholesale Carrier, 95th Percentile & VoIP
    Route::prefix('enterprise')->group(function (): void {
        Route::post('/circuits', [EnterpriseAndVoipController::class, 'registerCircuit'])->middleware('throttle:auth-endpoints');
        Route::post('/circuits/{id}/audit-sla', [EnterpriseAndVoipController::class, 'auditCircuitSla'])->middleware('throttle:auth-endpoints');
        Route::post('/circuits/{id}/samples', [EnterpriseAndVoipController::class, 'recordBandwidthSample'])->middleware('throttle:public-webhook');
        Route::post('/circuits/{id}/calculate-95th', [EnterpriseAndVoipController::class, 'calculate95thPercentile'])->middleware('throttle:auth-endpoints');
    });

    Route::prefix('wholesale')->group(function (): void {
        Route::post('/carriers', [EnterpriseAndVoipController::class, 'registerCarrier'])->middleware('throttle:auth-endpoints');
        Route::post('/carriers/{id}/tunnels', [EnterpriseAndVoipController::class, 'provisionTunnel'])->middleware('throttle:auth-endpoints');
        Route::post('/carriers/{id}/invoice', [EnterpriseAndVoipController::class, 'generateWholesaleInvoice'])->middleware('throttle:auth-endpoints');
    });

    Route::prefix('voip')->group(function (): void {
        Route::post('/trunks', [EnterpriseAndVoipController::class, 'registerSipTrunk'])->middleware('throttle:auth-endpoints');
        Route::post('/cdrs', [EnterpriseAndVoipController::class, 'ingestVoipCdr'])->middleware('throttle:public-webhook');
    });

    // Phase 3 (P2 Batch 2): Network Intelligence, BGP/IXP, DNS Sinkhole, OTDR & AI Forecasting
    Route::prefix('network/bgp')->group(function (): void {
        Route::post('/peers', [NetworkAndFieldIntelligenceController::class, 'registerBgpPeer'])->middleware('throttle:auth-endpoints');
        Route::post('/peers/{id}/telemetry', [NetworkAndFieldIntelligenceController::class, 'recordBgpTelemetry'])->middleware('throttle:public-webhook');
        Route::get('/ratios', [NetworkAndFieldIntelligenceController::class, 'getPeeringRatios'])->middleware('throttle:auth-endpoints');
    });

    Route::prefix('network/dns')->group(function (): void {
        Route::post('/rules', [NetworkAndFieldIntelligenceController::class, 'addSinkholeRule'])->middleware('throttle:auth-endpoints');
        Route::post('/evaluate', [NetworkAndFieldIntelligenceController::class, 'evaluateDnsQuery'])->middleware('throttle:public-webhook');
        Route::get('/compliance', [NetworkAndFieldIntelligenceController::class, 'getDnsCompliance'])->middleware('throttle:auth-endpoints');
    });

    Route::prefix('network/otdr')->group(function (): void {
        Route::post('/analyze', [NetworkAndFieldIntelligenceController::class, 'analyzeOtdrTrace'])->middleware('throttle:auth-endpoints');
    });

    Route::prefix('field-mobile')->group(function (): void {
        Route::post('/scan-qr', [NetworkAndFieldIntelligenceController::class, 'scanAssetQr'])->middleware('throttle:auth-endpoints');
        Route::post('/sync-offline', [NetworkAndFieldIntelligenceController::class, 'syncOfflineEvents'])->middleware('throttle:public-webhook');
    });

    Route::prefix('analytics/capacity')->group(function (): void {
        Route::post('/forecast', [NetworkAndFieldIntelligenceController::class, 'forecastResource'])->middleware('throttle:auth-endpoints');
        Route::post('/nearest-technician', [NetworkAndFieldIntelligenceController::class, 'findNearestTechnician'])->middleware('throttle:auth-endpoints');
    });

    // P2 Batch 3: High Availability, Banking Clearing, Anycast Topology & Disaster Recovery
    Route::prefix('clearing')->group(function (): void {
        Route::post('/batches', [HaAndBankingController::class, 'generateClearingBatch'])->middleware('throttle:auth-endpoints');
        Route::get('/batches/{id}/export', [HaAndBankingController::class, 'exportClearingBatch'])->middleware('throttle:auth-endpoints');
        Route::post('/batches/{id}/returns', [HaAndBankingController::class, 'processSettlementReturn'])->middleware('throttle:auth-endpoints');
    });

    Route::prefix('anycast')->group(function (): void {
        Route::post('/nodes', [HaAndBankingController::class, 'registerAnycastNode'])->middleware('throttle:auth-endpoints');
        Route::post('/nodes/{code}/health', [HaAndBankingController::class, 'recordAnycastHealth'])->middleware('throttle:public-webhook');
        Route::post('/nodes/{code}/drain', [HaAndBankingController::class, 'drainAnycastNode'])->middleware('throttle:auth-endpoints');
        Route::post('/nodes/{code}/announce', [HaAndBankingController::class, 'announceAnycastNode'])->middleware('throttle:auth-endpoints');
        Route::get('/status', [HaAndBankingController::class, 'getAnycastTopology'])->middleware('throttle:auth-endpoints');
    });

    Route::prefix('dr')->group(function (): void {
        Route::post('/drills', [HaAndBankingController::class, 'executeDrill'])->middleware('throttle:auth-endpoints');
        Route::get('/drills', [HaAndBankingController::class, 'listDrills'])->middleware('throttle:auth-endpoints');
    });

    Route::prefix('audit')->group(function (): void {
        Route::get('/verify-chain', [HaAndBankingController::class, 'verifyAuditChain'])->middleware('throttle:auth-endpoints');
    });

    // Release 2.0 (Epic 2): SIP Signaling Bridge (FreeSWITCH ESL / Kamailio API)
    Route::prefix('sip')->group(function (): void {
        Route::post('/authorize-invite', [SipSignalingController::class, 'authorizeInvite'])->middleware('throttle:public-webhook');
        Route::post('/process-bye', [SipSignalingController::class, 'processBye'])->middleware('throttle:public-webhook');
        Route::post('/release-reservation', [SipSignalingController::class, 'releaseReservation'])->middleware('throttle:public-webhook');
    });

    // Phase 6: Multi-Tenant Scoped & RBAC Protected Endpoints
    Route::middleware(['auth.token', 'throttle:api-v1'])->group(function (): void {
        // Subscribers (Resellers, Admins, NOC)
        Route::get('/subscribers', [SubscriberController::class, 'index']);
        Route::get('/subscribers/{id}', [SubscriberController::class, 'show']);
        Route::post('/subscribers', [SubscriberController::class, 'store']);
        Route::put('/subscribers/{id}', [SubscriberController::class, 'update']);

        // Invoices (Billing, Admins, Resellers)
        Route::get('/invoices', [InvoiceController::class, 'index']);
        Route::get('/invoices/{id}', [InvoiceController::class, 'show']);

        // IP Pools allocated to Tenant
        Route::get('/ip-pools', [IpPoolController::class, 'index']);

        // Tenants Management (SuperAdmin only)
        Route::middleware(['role:SuperAdmin', 'throttle:api-v1'])->group(function (): void {
            Route::get('/tenants', [TenantController::class, 'index']);
            Route::get('/tenants/{id}', [TenantController::class, 'show']);
        });
    });

    // Release 2.2: Mobile Self-Care & Push Notification Gateway Endpoints
    Route::prefix('mobile')->group(function (): void {
        Route::get('/profile', [MobileSelfCareController::class, 'profile'])->middleware('throttle:auth-endpoints');
        Route::get('/usage', [MobileSelfCareController::class, 'usage'])->middleware('throttle:auth-endpoints');
        Route::get('/invoices', [MobileSelfCareController::class, 'invoices'])->middleware('throttle:auth-endpoints');
        Route::post('/diagnose', [MobileSelfCareController::class, 'diagnose'])->middleware('throttle:auth-endpoints');
        Route::post('/boost', [MobileSelfCareController::class, 'boost'])->middleware('throttle:auth-endpoints');
        Route::post('/devices/register', [MobileSelfCareController::class, 'registerDevice'])->middleware('throttle:auth-endpoints');
        Route::get('/notifications', [MobileSelfCareController::class, 'notifications'])->middleware('throttle:auth-endpoints');

        // Self-Care Client URL Aliases
        Route::prefix('selfcare')->group(function (): void {
            Route::get('/dashboard', [MobileSelfCareController::class, 'profile'])->middleware('throttle:auth-endpoints');
            Route::get('/usage', [MobileSelfCareController::class, 'usage'])->middleware('throttle:auth-endpoints');
            Route::get('/optical-diagnostics', [MobileSelfCareController::class, 'diagnose'])->middleware('throttle:auth-endpoints');
            Route::post('/speed-boost', [MobileSelfCareController::class, 'boost'])->middleware('throttle:auth-endpoints');
            Route::post('/device/register', [MobileSelfCareController::class, 'registerDevice'])->middleware('throttle:auth-endpoints');
        });
    });

    // Release 2.3: Tier-1 AI Autonomous Support Bot (WhatsApp & Web Copilot)
    Route::prefix('support/bot')->group(function (): void {
        Route::post('/query', [SupportBotController::class, 'query'])->middleware('throttle:ai-endpoints');
        Route::match(['get', 'post'], '/webhook', [SupportBotController::class, 'whatsappWebhook'])->middleware('throttle:public-webhook');
    });
});
