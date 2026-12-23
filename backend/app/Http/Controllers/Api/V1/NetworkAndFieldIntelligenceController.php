<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesStrictTenantContext;
use App\Http\Controllers\Controller;
use App\Services\Analytics\CapacityForecastingService;
use App\Services\FieldOps\MobileFieldOpsService;
use App\Services\Monitoring\OtdrFaultLocalizationService;
use App\Services\Network\BgpPeeringAnalysisService;
use App\Services\Network\DnsSinkholeService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 3 (P2 Batch 2): Network Intelligence, BGP/IXP, DNS Sinkhole, OTDR & AI Forecasting Controller
 */
class NetworkAndFieldIntelligenceController extends Controller
{
    use ResolvesStrictTenantContext;

    public function __construct(
        protected BgpPeeringAnalysisService $bgpService,
        protected DnsSinkholeService $dnsService,
        protected OtdrFaultLocalizationService $otdrService,
        protected MobileFieldOpsService $mobileService,
        protected CapacityForecastingService $capacityService,
        protected TenantContext $tenantContext
    ) {}

    // --- P2-2: BGP Peering & IXP Optimization ---

    public function registerBgpPeer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'nullable|integer',
            'peer_name' => 'required|string',
            'peer_type' => 'nullable|string|in:ixp,transit,cache,private',
            'remote_asn' => 'required|integer',
            'remote_ip' => 'required|ip',
            'local_ip' => 'required|ip',
            'status' => 'nullable|string|in:established,idle,active,down',
            'prefixes_received' => 'nullable|integer',
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);
        $peer = $this->bgpService->registerPeer($tenantId, $validated);

        return response()->json([
            'status' => 'success',
            'data' => $peer,
        ], 201);
    }

    public function recordBgpTelemetry(Request $request, string $peerId): JsonResponse
    {
        $validated = $request->validate([
            'in_bps' => 'required|integer|min:0',
            'out_bps' => 'required|integer|min:0',
            'uptime_seconds' => 'nullable|integer|min:0',
            'flaps_count' => 'nullable|integer|min:0',
        ]);

        $telemetry = $this->bgpService->recordTelemetry(
            $peerId,
            (int) $validated['in_bps'],
            (int) $validated['out_bps'],
            (int) ($validated['uptime_seconds'] ?? 3600),
            (int) ($validated['flaps_count'] ?? 0)
        );

        return response()->json([
            'status' => 'success',
            'data' => $telemetry,
        ], 201);
    }

    public function getPeeringRatios(Request $request): JsonResponse
    {
        $tenantId = $this->resolveStrictTenantId($request, $request->query('tenant_id'));
        $ratios = $this->bgpService->analyzePeeringRatios($tenantId);

        return response()->json([
            'status' => 'success',
            'data' => $ratios,
        ]);
    }

    // --- P2-3: DNS Sinkholing & Regulatory Content Filtering ---

    public function addSinkholeRule(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'nullable|integer',
            'domain' => 'required|string',
            'category' => 'nullable|string',
            'sinkhole_ip' => 'nullable|ip',
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);
        $rule = $this->dnsService->addRule(
            $tenantId,
            $validated['domain'],
            $validated['category'] ?? 'btrc_mandatory',
            $validated['sinkhole_ip'] ?? '10.254.254.254'
        );

        return response()->json([
            'status' => 'success',
            'data' => $rule,
        ], 201);
    }

    public function evaluateDnsQuery(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'nullable|integer',
            'domain' => 'required|string',
            'client_ip' => 'required|ip',
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null, allowUnauthenticatedExplicit: true);
        $result = $this->dnsService->evaluateDnsQuery($tenantId, $validated['domain'], $validated['client_ip']);

        return response()->json([
            'status' => 'success',
            'data' => $result,
        ]);
    }

    public function getDnsCompliance(Request $request): JsonResponse
    {
        $tenantId = $this->resolveStrictTenantId($request, $request->query('tenant_id'));
        $summary = $this->dnsService->getComplianceSummary($tenantId);

        return response()->json([
            'status' => 'success',
            'data' => $summary,
        ]);
    }

    // --- P2-4: OTDR Distance Fault Localization ---

    public function analyzeOtdrTrace(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'nullable|integer',
            'circuit_or_port_ref' => 'required|string',
            'optical_loss_db' => 'required|numeric',
            'fault_distance_meters' => 'nullable|numeric',
            'round_trip_time_ns' => 'nullable|numeric',
            'fiber_refractive_index' => 'nullable|numeric',
            'estimated_location_address' => 'nullable|string',
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);
        $trace = $this->otdrService->analyzeTrace($tenantId, $validated);

        return response()->json([
            'status' => 'success',
            'data' => $trace,
        ], 201);
    }

    // --- P2-8: Field Ops Mobile App Offline Synchronization ---

    public function scanAssetQr(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'nullable|integer',
            'qr_token' => 'required|string|max:255',
            'technician_id' => 'required|uuid',
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);
        $result = $this->mobileService->scanAssetQr($tenantId, $validated['qr_token'], $validated['technician_id']);

        return response()->json([
            'status' => 'success',
            'data' => $result,
        ]);
    }

    public function syncOfflineEvents(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'nullable|integer',
            'technician_id' => 'required|uuid',
            'device_uuid' => 'required|string|max:64',
            'events' => 'required|array|max:200',
            'events.*.event_id' => 'nullable|uuid',
            'events.*.client_event_id' => 'nullable|string|max:128',
            'events.*.idempotency_key' => 'nullable|string|max:128',
            'events.*.event_type' => 'nullable|string|max:64',
            'events.*.event_data' => 'nullable|array',
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);

        /** @var array<int, array<string, mixed>> $events */
        $events = $validated['events'];
        ksort($events);

        $result = $this->mobileService->syncOfflineEvents(
            $tenantId,
            $validated['technician_id'],
            $validated['device_uuid'],
            array_values($events)
        );

        return response()->json($result, 201);
    }

    // --- P2-13: AI Capacity Exhaustion Forecasting & Nearest Dispatch ---

    public function forecastResource(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'nullable|integer',
            'resource_type' => 'required|string|in:pon_port,olt_uplink,cgnat_pool',
            'resource_id' => 'required|string',
            'current_utilization_pct' => 'required|numeric|min:0|max:100',
            'daily_growth_rate_pct' => 'required|numeric|min:0',
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);
        $forecast = $this->capacityService->forecastResource(
            $tenantId,
            $validated['resource_type'],
            $validated['resource_id'],
            (float) $validated['current_utilization_pct'],
            (float) $validated['daily_growth_rate_pct']
        );

        return response()->json([
            'status' => 'success',
            'data' => $forecast,
        ], 201);
    }

    public function findNearestTechnician(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'nullable|integer',
            'lat' => 'required|numeric|between:-90,90',
            'lng' => 'required|numeric|between:-180,180',
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);
        $tech = $this->capacityService->findNearestTechnician($tenantId, (float) $validated['lat'], (float) $validated['lng']);

        return response()->json([
            'status' => 'success',
            'data' => $tech,
        ]);
    }
}
