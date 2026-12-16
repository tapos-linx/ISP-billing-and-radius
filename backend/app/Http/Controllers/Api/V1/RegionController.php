<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Region;
use App\Services\Monitoring\RegionalMonitoringService;
use App\Services\Tenant\TenantContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P2-11: Multi-Region Monitoring Controller
 *
 * Manages regions, health snapshots, alerts, cross-region incidents,
 * and capacity forecasts. Delegates to RegionalMonitoringService.
 * Tenant-scoped and rate-limited via the api-v1 throttle in routes/api.php.
 */
class RegionController extends Controller
{
    public function __construct(
        protected RegionalMonitoringService $monitoringService,
        protected TenantContext $tenantContext
    ) {}

    /**
     * List all active regions.
     */
    public function index(): JsonResponse
    {
        $regions = Region::active()->orderBy('name')->get();

        return response()->json([
            'success' => true,
            'data' => $regions->map(function ($r) {
                return [
                    'id' => $r->id,
                    'name' => $r->name,
                    'code' => $r->code,
                    'timezone' => $r->timezone,
                    'country_code' => $r->country_code,
                    'label' => $r->label,
                ];
            }),
            'error' => null,
        ], 200);
    }

    /**
     * Show a specific region.
     */
    public function show(string $code): JsonResponse
    {
        $region = Region::where('code', $code)->first();

        if (! $region) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'Region not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $region->id,
                'name' => $region->name,
                'code' => $region->code,
                'timezone' => $region->timezone,
                'country_code' => $region->country_code,
                'label' => $region->label,
            ],
            'error' => null,
        ], 200);
    }

    /**
     * Capture a regional health snapshot.
     */
    public function captureSnapshot(Request $request): JsonResponse
    {
        $data = $request->validate([
            'region_id' => ['required', 'integer', 'exists:regions,id'],
            'total_subscribers' => ['sometimes', 'integer', 'min:0'],
            'active_subscribers' => ['sometimes', 'integer', 'min:0'],
            'offline_subscribers' => ['sometimes', 'integer', 'min:0'],
            'overall_availability_pct' => ['sometimes', 'numeric', 'between:0,100'],
            'avg_latency_ms' => ['sometimes', 'numeric', 'min:0'],
            'avg_packet_loss_pct' => ['sometimes', 'numeric', 'between:0,100'],
            'active_alarms' => ['sometimes', 'integer', 'min:0'],
            'critical_alarms' => ['sometimes', 'integer', 'min:0'],
            'bandwidth_utilization_pct' => ['sometimes', 'numeric', 'between:0,100'],
            'mrr_bdt' => ['sometimes', 'numeric', 'min:0'],
            'new_connections_today' => ['sometimes', 'integer', 'min:0'],
            'churn_today' => ['sometimes', 'integer', 'min:0'],
            'pop_metrics' => ['sometimes', 'array'],
            'olt_metrics' => ['sometimes', 'array'],
            'radius_metrics' => ['sometimes', 'array'],
            'captured_at' => ['sometimes', 'date'],
        ]);

        $tenantId = (int) ($this->tenantContext->getTenantId() ?? 1);

        $snapshot = $this->monitoringService->captureSnapshot($tenantId, $data);

        return response()->json([
            'status' => 'success',
            'data' => [
                'snapshot_id' => $snapshot->snapshot_id,
                'region_id' => $snapshot->region_id,
                'total_subscribers' => $snapshot->total_subscribers,
                'active_subscribers' => $snapshot->active_subscribers,
                'offline_subscribers' => $snapshot->offline_subscribers,
                'overall_availability_pct' => (float) $snapshot->overall_availability_pct,
                'avg_latency_ms' => (float) $snapshot->avg_latency_ms,
                'avg_packet_loss_pct' => (float) $snapshot->avg_packet_loss_pct,
                'active_alarms' => $snapshot->active_alarms,
                'critical_alarms' => $snapshot->critical_alarms,
                'bandwidth_utilization_pct' => (float) $snapshot->bandwidth_utilization_pct,
                'mrr_bdt' => (float) $snapshot->mrr_bdt,
                'new_connections_today' => $snapshot->new_connections_today,
                'churn_today' => $snapshot->churn_today,
                'captured_at' => $snapshot->captured_at instanceof Carbon ? $snapshot->captured_at->toISOString() : (string) $snapshot->captured_at,
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * List regional health snapshots.
     */
    public function listSnapshots(Request $request): JsonResponse
    {
        $tenantId = (int) ($this->tenantContext->getTenantId() ?? 1);

        $snapshots = $this->monitoringService->listSnapshots($tenantId, [
            'region_id' => $request->query('region_id'),
            'per_page' => (int) $request->query('per_page', 25),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $snapshots->items(),
            'error' => null,
            'meta' => [
                'current_page' => $snapshots->currentPage(),
                'per_page' => $snapshots->perPage(),
                'total' => $snapshots->total(),
            ],
        ]);
    }

    /**
     * List regional alerts.
     */
    public function listAlerts(Request $request): JsonResponse
    {
        $tenantId = (int) ($this->tenantContext->getTenantId() ?? 1);

        $alerts = $this->monitoringService->listAlerts($tenantId, [
            'region_id' => $request->query('region_id'),
            'severity' => $request->query('severity'),
            'acknowledged' => $request->query('acknowledged'),
            'per_page' => (int) $request->query('per_page', 25),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $alerts->items(),
            'error' => null,
            'meta' => [
                'current_page' => $alerts->currentPage(),
                'per_page' => $alerts->perPage(),
                'total' => $alerts->total(),
            ],
        ]);
    }

    /**
     * Acknowledge a regional alert.
     */
    public function acknowledgeAlert(string $alertId): JsonResponse
    {
        $userId = (string) 1; // System actor

        $alert = $this->monitoringService->acknowledgeAlert($alertId, $userId);

        if ($alert === null) {
            return response()->json([
                'status' => 'error',
                'data' => null,
                'error' => 'Alert not found',
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'alert_id' => $alert->alert_id,
                'acknowledged' => $alert->acknowledged,
                'acknowledged_at' => $alert->acknowledged_at instanceof Carbon ? $alert->acknowledged_at->toISOString() : (string) $alert->acknowledged_at,
            ],
            'error' => null,
        ]);
    }

    /**
     * Auto-resolve alerts that are no longer breaching thresholds.
     */
    public function autoResolveAlerts(): JsonResponse
    {
        $tenantId = (int) ($this->tenantContext->getTenantId() ?? 1);

        $resolved = $this->monitoringService->autoResolveAlerts($tenantId);

        return response()->json([
            'status' => 'success',
            'data' => [
                'resolved_count' => $resolved,
            ],
            'error' => null,
        ]);
    }

    /**
     * Create a cross-region incident.
     */
    public function createIncident(Request $request): JsonResponse
    {
        $data = $request->validate([
            'incident_type' => ['required', 'string', 'max:64'],
            'title' => ['required', 'string', 'max:256'],
            'description' => ['sometimes', 'string'],
            'affected_regions' => ['required', 'array', 'min:2'],
            'affected_regions.*' => ['integer', 'exists:regions,id'],
            'affected_pops' => ['sometimes', 'array'],
            'affected_pops.*' => ['string', 'max:128'],
            'severity' => ['sometimes', 'string', 'max:16'],
            'lead_investigator' => ['sometimes', 'string', 'max:128'],
            'estimated_impact_bdt' => ['sometimes', 'numeric', 'min:0'],
            'started_at' => ['sometimes', 'date'],
        ]);

        $tenantId = (int) ($this->tenantContext->getTenantId() ?? 1);

        $incident = $this->monitoringService->createCrossRegionIncident([
            'tenant_id' => $tenantId,
            'incident_type' => $data['incident_type'],
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'affected_regions' => $data['affected_regions'],
            'affected_pops' => $data['affected_pops'] ?? null,
            'severity' => $data['severity'] ?? null,
            'lead_investigator' => $data['lead_investigator'] ?? null,
            'estimated_impact_bdt' => $data['estimated_impact_bdt'] ?? 0.0,
            'started_at' => $data['started_at'] ?? null,
        ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'incident_id' => $incident->incident_id,
                'tenant_id' => $incident->tenant_id,
                'incident_type' => $incident->incident_type,
                'title' => $incident->title,
                'affected_regions' => $incident->affected_regions,
                'severity' => $incident->severity,
                'status' => $incident->status,
                'started_at' => $incident->started_at instanceof Carbon ? $incident->started_at->toISOString() : (string) $incident->started_at,
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * List cross-region incidents.
     */
    public function listIncidents(Request $request): JsonResponse
    {
        $tenantId = (int) ($this->tenantContext->getTenantId() ?? 1);

        $incidents = $this->monitoringService->listIncidents($tenantId, [
            'status' => $request->query('status'),
            'severity' => $request->query('severity'),
            'per_page' => (int) $request->query('per_page', 25),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $incidents->items(),
            'error' => null,
            'meta' => [
                'current_page' => $incidents->currentPage(),
                'per_page' => $incidents->perPage(),
                'total' => $incidents->total(),
            ],
        ]);
    }

    /**
     * Update a cross-region incident.
     */
    public function updateIncident(Request $request, string $incidentId): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'string', 'in:open,investigating,resolved,closed'],
            'root_cause_analysis' => ['sometimes', 'array'],
            'remediation_actions' => ['sometimes', 'array'],
            'timeline' => ['sometimes', 'array'],
            'estimated_impact_bdt' => ['sometimes', 'numeric', 'min:0'],
        ]);

        $incident = $this->monitoringService->updateIncident($incidentId, $data);

        if ($incident === null) {
            return response()->json([
                'status' => 'error',
                'data' => null,
                'error' => 'Incident not found',
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'incident_id' => $incident->incident_id,
                'status' => $incident->status,
                'resolved_at' => $incident->resolved_at instanceof Carbon ? $incident->resolved_at->toISOString() : (string) $incident->resolved_at,
            ],
            'error' => null,
        ]);
    }

    /**
     * Generate a regional capacity forecast.
     */
    public function generateForecast(Request $request): JsonResponse
    {
        $data = $request->validate([
            'region_id' => ['required', 'integer', 'exists:regions,id'],
            'resource_type' => ['required', 'string', 'max:64'],
            'resource_id' => ['required', 'string', 'max:128'],
            'current_utilization_pct' => ['required', 'numeric', 'between:0,100'],
            'daily_growth_rate_pct' => ['sometimes', 'numeric'],
            'forecasted_at' => ['sometimes', 'date'],
        ]);

        $tenantId = (int) ($this->tenantContext->getTenantId() ?? 1);

        $forecast = $this->monitoringService->generateForecast([
            'tenant_id' => $tenantId,
            'region_id' => $data['region_id'],
            'resource_type' => $data['resource_type'],
            'resource_id' => $data['resource_id'],
            'current_utilization_pct' => (float) $data['current_utilization_pct'],
            'daily_growth_rate_pct' => $data['daily_growth_rate_pct'] ?? 0.1,
            'forecasted_at' => $data['forecasted_at'] ?? null,
        ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'forecast_id' => $forecast->forecast_id,
                'region_id' => $forecast->region_id,
                'resource_type' => $forecast->resource_type,
                'resource_id' => $forecast->resource_id,
                'current_utilization_pct' => (float) $forecast->current_utilization_pct,
                'daily_growth_rate_pct' => (float) $forecast->daily_growth_rate_pct,
                'days_to_exhaustion' => $forecast->days_to_exhaustion,
                'projected_utilization_30d' => (float) $forecast->projected_utilization_30d,
                'projected_utilization_90d' => (float) $forecast->projected_utilization_90d,
                'recommended_action' => $forecast->recommended_action,
                'priority' => $forecast->priority,
                'forecasted_at' => $forecast->forecasted_at instanceof Carbon ? $forecast->forecasted_at->toISOString() : (string) $forecast->forecasted_at,
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * List capacity forecasts.
     */
    public function listForecasts(Request $request): JsonResponse
    {
        $tenantId = (int) ($this->tenantContext->getTenantId() ?? 1);

        $forecasts = $this->monitoringService->listForecasts($tenantId, [
            'region_id' => $request->query('region_id'),
            'resource_type' => $request->query('resource_type'),
            'priority' => $request->query('priority'),
            'per_page' => (int) $request->query('per_page', 25),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $forecasts->items(),
            'error' => null,
            'meta' => [
                'current_page' => $forecasts->currentPage(),
                'per_page' => $forecasts->perPage(),
                'total' => $forecasts->total(),
            ],
        ]);
    }

    /**
     * Get a regional dashboard roll-up.
     */
    public function dashboard(): JsonResponse
    {
        $tenantId = (int) ($this->tenantContext->getTenantId() ?? 1);

        $dashboard = $this->monitoringService->getRegionalDashboard($tenantId);

        return response()->json([
            'status' => 'success',
            'data' => $dashboard,
            'error' => null,
        ]);
    }
}
