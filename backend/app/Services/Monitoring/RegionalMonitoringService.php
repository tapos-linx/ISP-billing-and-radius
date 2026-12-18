<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Models\CrossRegionIncident;
use App\Models\Region;
use App\Models\RegionalAlert;
use App\Models\RegionalCapacityForecast;
use App\Models\RegionalHealthSnapshot;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

/**
 * P2-11: Multi-Region Monitoring Service
 *
 * Captures regional health snapshots, evaluates alert thresholds,
 * manages cross-region incidents, and generates capacity forecasts.
 * Snapshot capture from live telemetry is clearly labeled as simulation
 * until a live metrics pipeline is wired.
 */
class RegionalMonitoringService
{
    /**
     * Capture a regional health snapshot (simulation from real inputs when available).
     *
     * @param  array{
     *     tenant_id: int,
     *     region_id: int,
     *     total_subscribers?: int,
     *     active_subscribers?: int,
     *     offline_subscribers?: int,
     *     overall_availability_pct?: float,
     *     avg_latency_ms?: float,
     *     avg_packet_loss_pct?: float,
     *     active_alarms?: int,
     *     critical_alarms?: int,
     *     bandwidth_utilization_pct?: float,
     *     mrr_bdt?: float,
     *     new_connections_today?: int,
     *     churn_today?: int,
     *     pop_metrics?: array|null,
     *     olt_metrics?: array|null,
     *     radius_metrics?: array|null,
     *     captured_at?: string,
     * }  $data
     */
    public function captureSnapshot(int $tenantId, array $data): RegionalHealthSnapshot
    {
        $region = Region::findOrFail($data['region_id']);

        $snapshot = RegionalHealthSnapshot::withoutGlobalScopes()->create([
            'snapshot_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'region_id' => $data['region_id'],
            'total_subscribers' => $data['total_subscribers'] ?? 0,
            'active_subscribers' => $data['active_subscribers'] ?? 0,
            'offline_subscribers' => $data['offline_subscribers'] ?? 0,
            'overall_availability_pct' => $data['overall_availability_pct'] ?? 100.0,
            'avg_latency_ms' => $data['avg_latency_ms'] ?? 0.0,
            'avg_packet_loss_pct' => $data['avg_packet_loss_pct'] ?? 0.0,
            'active_alarms' => $data['active_alarms'] ?? 0,
            'critical_alarms' => $data['critical_alarms'] ?? 0,
            'bandwidth_utilization_pct' => $data['bandwidth_utilization_pct'] ?? 0.0,
            'mrr_bdt' => $data['mrr_bdt'] ?? 0.0,
            'new_connections_today' => $data['new_connections_today'] ?? 0,
            'churn_today' => $data['churn_today'] ?? 0,
            'pop_metrics' => $data['pop_metrics'] ?? null,
            'olt_metrics' => $data['olt_metrics'] ?? null,
            'radius_metrics' => $data['radius_metrics'] ?? null,
            'captured_at' => $data['captured_at'] ?? Carbon::now()->toDateTimeString(),
        ]);

        // Evaluate alert thresholds after snapshot capture
        $this->evaluateThresholds($tenantId, $snapshot);

        return $snapshot;
    }

    /**
     * Evaluate alert thresholds against a snapshot and create alerts if breached.
     *
     * @return list<RegionalAlert>
     */
    public function evaluateThresholds(int $tenantId, RegionalHealthSnapshot $snapshot): array
    {
        $alerts = [];
        $region = $snapshot->region;
        $regionName = $region instanceof Region ? $region->name : 'Unknown';

        // Availability threshold
        if ($snapshot->overall_availability_pct < 99.0) {
            $alerts[] = $this->createAlert($tenantId, [
                'region_id' => $snapshot->region_id,
                'alert_type' => 'availability_degraded',
                'severity' => $snapshot->overall_availability_pct < 95.0 ? 'critical' : 'high',
                'title' => "Availability degraded in {$regionName}",
                'description' => "Overall availability dropped to {$snapshot->overall_availability_pct}%",
                'affected_resources' => ['availability'],
                'threshold_breached' => [
                    'metric' => 'overall_availability_pct',
                    'threshold' => 99.0,
                    'actual' => $snapshot->overall_availability_pct,
                ],
                'triggered_at' => $snapshot->captured_at,
            ]);
        }

        // Latency threshold
        if ($snapshot->avg_latency_ms > 100) {
            $alerts[] = $this->createAlert($tenantId, [
                'region_id' => $snapshot->region_id,
                'alert_type' => 'high_latency',
                'severity' => $snapshot->avg_latency_ms > 300 ? 'critical' : 'high',
                'title' => "High latency detected in {$regionName}",
                'description' => "Average latency is {$snapshot->avg_latency_ms}ms",
                'affected_resources' => ['latency'],
                'threshold_breached' => [
                    'metric' => 'avg_latency_ms',
                    'threshold' => 100,
                    'actual' => $snapshot->avg_latency_ms,
                ],
                'triggered_at' => $snapshot->captured_at,
            ]);
        }

        // Packet loss threshold
        if ($snapshot->avg_packet_loss_pct > 1.0) {
            $alerts[] = $this->createAlert($tenantId, [
                'region_id' => $snapshot->region_id,
                'alert_type' => 'packet_loss',
                'severity' => $snapshot->avg_packet_loss_pct > 5.0 ? 'critical' : 'high',
                'title' => "Packet loss detected in {$regionName}",
                'description' => "Average packet loss is {$snapshot->avg_packet_loss_pct}%",
                'affected_resources' => ['packet_loss'],
                'threshold_breached' => [
                    'metric' => 'avg_packet_loss_pct',
                    'threshold' => 1.0,
                    'actual' => $snapshot->avg_packet_loss_pct,
                ],
                'triggered_at' => $snapshot->captured_at,
            ]);
        }

        // Bandwidth utilization threshold
        if ($snapshot->bandwidth_utilization_pct > 85.0) {
            $alerts[] = $this->createAlert($tenantId, [
                'region_id' => $snapshot->region_id,
                'alert_type' => 'bandwidth_saturation',
                'severity' => $snapshot->bandwidth_utilization_pct > 95.0 ? 'critical' : 'high',
                'title' => "Bandwidth saturation in {$regionName}",
                'description' => "Bandwidth utilization at {$snapshot->bandwidth_utilization_pct}%",
                'affected_resources' => ['bandwidth'],
                'threshold_breached' => [
                    'metric' => 'bandwidth_utilization_pct',
                    'threshold' => 85.0,
                    'actual' => $snapshot->bandwidth_utilization_pct,
                ],
                'triggered_at' => $snapshot->captured_at,
            ]);
        }

        // Critical alarms threshold
        if ($snapshot->critical_alarms > 0) {
            $alerts[] = $this->createAlert($tenantId, [
                'region_id' => $snapshot->region_id,
                'alert_type' => 'critical_alarms',
                'severity' => 'critical',
                'title' => "Critical alarms active in {$regionName}",
                'description' => "{$snapshot->critical_alarms} critical alarms active",
                'affected_resources' => ['alarms'],
                'threshold_breached' => [
                    'metric' => 'critical_alarms',
                    'threshold' => 0,
                    'actual' => $snapshot->critical_alarms,
                ],
                'triggered_at' => $snapshot->captured_at,
            ]);
        }

        return $alerts;
    }

    /**
     * Create a regional alert.
     *
     * @param  array{
     *     region_id: int,
     *     alert_type: string,
     *     severity: string,
     *     title: string,
     *     description?: string|null,
     *     affected_resources?: array|null,
     *     threshold_breached?: array|null,
     *     triggered_at: string,
     * }  $data
     */
    public function createAlert(int $tenantId, array $data): RegionalAlert
    {
        Region::findOrFail($data['region_id']);

        $alert = RegionalAlert::withoutGlobalScopes()->create([
            'alert_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'region_id' => $data['region_id'],
            'alert_type' => $data['alert_type'],
            'severity' => $data['severity'],
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'affected_resources' => $data['affected_resources'] ?? null,
            'threshold_breached' => $data['threshold_breached'] ?? null,
            'acknowledged' => false,
            'acknowledged_by' => null,
            'acknowledged_at' => null,
            'auto_resolved' => false,
            'resolved_at' => null,
            'triggered_at' => $data['triggered_at'],
        ]);

        return $alert;
    }

    /**
     * Acknowledge a regional alert.
     */
    public function acknowledgeAlert(string $alertId, string $userId): ?RegionalAlert
    {
        $alert = RegionalAlert::withoutGlobalScopes()->where('alert_id', $alertId)->first();

        if ($alert === null) {
            return null;
        }

        $alert->update([
            'acknowledged' => true,
            'acknowledged_by' => $userId,
            'acknowledged_at' => Carbon::now()->toDateTimeString(),
        ]);

        return $alert->fresh();
    }

    /**
     * Auto-resolve alerts that are no longer breaching thresholds.
     *
     * @return int Number of alerts resolved
     */
    public function autoResolveAlerts(int $tenantId): int
    {
        $openAlerts = RegionalAlert::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('acknowledged', false)
            ->where('auto_resolved', false)
            ->get();

        $resolved = 0;

        foreach ($openAlerts as $alert) {
            $latestSnapshot = RegionalHealthSnapshot::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('region_id', $alert->region_id)
                ->latest('captured_at')
                ->first();

            if ($latestSnapshot === null) {
                continue;
            }

            $shouldResolve = false;

            switch ($alert->alert_type) {
                case 'availability_degraded':
                    $shouldResolve = $latestSnapshot->overall_availability_pct >= 99.0;
                    break;
                case 'high_latency':
                    $shouldResolve = $latestSnapshot->avg_latency_ms <= 100;
                    break;
                case 'packet_loss':
                    $shouldResolve = $latestSnapshot->avg_packet_loss_pct <= 1.0;
                    break;
                case 'bandwidth_saturation':
                    $shouldResolve = $latestSnapshot->bandwidth_utilization_pct <= 85.0;
                    break;
                case 'critical_alarms':
                    $shouldResolve = $latestSnapshot->critical_alarms === 0;
                    break;
            }

            if ($shouldResolve) {
                $alert->update([
                    'auto_resolved' => true,
                    'resolved_at' => Carbon::now()->toDateTimeString(),
                ]);
                $resolved++;
            }
        }

        return $resolved;
    }

    /**
     * Create a cross-region incident.
     *
     * @param  array{
     *     tenant_id: int,
     *     incident_type: string,
     *     title: string,
     *     description?: string|null,
     *     affected_regions: list<int>,
     *     affected_pops?: list<string>|null,
     *     severity?: string,
     *     lead_investigator?: string|null,
     *     estimated_impact_bdt?: float,
     *     started_at?: string,
     * }  $data
     */
    public function createCrossRegionIncident(array $data): CrossRegionIncident
    {
        $incident = CrossRegionIncident::withoutGlobalScopes()->create([
            'incident_id' => (string) Str::uuid(),
            'tenant_id' => $data['tenant_id'],
            'incident_type' => $data['incident_type'],
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'affected_regions' => $data['affected_regions'],
            'affected_pops' => $data['affected_pops'] ?? null,
            'severity' => $data['severity'] ?? 'high',
            'status' => 'open',
            'lead_investigator' => $data['lead_investigator'] ?? null,
            'timeline' => [
                [
                    'timestamp' => $data['started_at'] ?? Carbon::now()->toISOString(),
                    'event' => 'Incident created',
                    'details' => $data['description'] ?? 'Cross-region incident detected',
                ],
            ],
            'root_cause_analysis' => null,
            'remediation_actions' => null,
            'estimated_impact_bdt' => $data['estimated_impact_bdt'] ?? 0.0,
            'started_at' => $data['started_at'] ?? Carbon::now()->toDateTimeString(),
            'resolved_at' => null,
        ]);

        return $incident;
    }

    /**
     * Update a cross-region incident.
     */
    public function updateIncident(string $incidentId, array $data): ?CrossRegionIncident
    {
        $incident = CrossRegionIncident::withoutGlobalScopes()->where('incident_id', $incidentId)->first();

        if ($incident === null) {
            return null;
        }

        $updateData = [];

        if (isset($data['status'])) {
            $updateData['status'] = $data['status'];
            if ($data['status'] === 'resolved') {
                $updateData['resolved_at'] = Carbon::now()->toDateTimeString();
            }
        }

        if (isset($data['root_cause_analysis'])) {
            $updateData['root_cause_analysis'] = $data['root_cause_analysis'];
        }

        if (isset($data['remediation_actions'])) {
            $updateData['remediation_actions'] = $data['remediation_actions'];
        }

        if (isset($data['timeline'])) {
            $existingTimeline = is_array($incident->timeline) ? $incident->timeline : [];
            $incomingTimeline = is_array($data['timeline']) ? $data['timeline'] : [];
            $updateData['timeline'] = array_merge($existingTimeline, $incomingTimeline);
        }

        if (isset($data['estimated_impact_bdt'])) {
            $updateData['estimated_impact_bdt'] = $data['estimated_impact_bdt'];
        }

        if (! empty($updateData)) {
            $incident->update($updateData);
        }

        return $incident->fresh();
    }

    /**
     * Generate a regional capacity forecast (simulation).
     *
     * @param  array{
     *     tenant_id: int,
     *     region_id: int,
     *     resource_type: string,
     *     resource_id: string,
     *     current_utilization_pct: float,
     *     daily_growth_rate_pct?: float,
     *     forecasted_at?: string,
     * }  $data
     */
    public function generateForecast(array $data): RegionalCapacityForecast
    {
        Region::findOrFail($data['region_id']);

        $currentUtilization = (float) $data['current_utilization_pct'];
        $dailyGrowthRate = (float) ($data['daily_growth_rate_pct'] ?? 0.1);

        $daysToExhaustion = $dailyGrowthRate > 0
            ? (int) ceil((100.0 - $currentUtilization) / $dailyGrowthRate)
            : 9999;

        $forecast = RegionalCapacityForecast::withoutGlobalScopes()->create([
            'forecast_id' => (string) Str::uuid(),
            'tenant_id' => $data['tenant_id'],
            'region_id' => $data['region_id'],
            'resource_type' => $data['resource_type'],
            'resource_id' => $data['resource_id'],
            'current_utilization_pct' => $currentUtilization,
            'daily_growth_rate_pct' => $dailyGrowthRate,
            'days_to_exhaustion' => $daysToExhaustion,
            'projected_utilization_30d' => round(min(100.0, $currentUtilization + ($dailyGrowthRate * 30)), 2),
            'projected_utilization_90d' => round(min(100.0, $currentUtilization + ($dailyGrowthRate * 90)), 2),
            'recommended_action' => $this->getRecommendedAction($currentUtilization, $daysToExhaustion),
            'priority' => $this->getPriority($daysToExhaustion),
            'forecasted_at' => $data['forecasted_at'] ?? Carbon::now()->toDateTimeString(),
        ]);

        return $forecast;
    }

    /**
     * List regional health snapshots.
     *
     * @return LengthAwarePaginator<int, RegionalHealthSnapshot>
     */
    public function listSnapshots(int $tenantId, array $filters = []): LengthAwarePaginator
    {
        $query = RegionalHealthSnapshot::withoutGlobalScopes()
            ->where('tenant_id', $tenantId);

        if (! empty($filters['region_id'])) {
            $query->where('region_id', $filters['region_id']);
        }

        return $query->orderByDesc('captured_at')
            ->paginate((int) ($filters['per_page'] ?? 25));
    }

    /**
     * List regional alerts.
     *
     * @return LengthAwarePaginator<int, RegionalAlert>
     */
    public function listAlerts(int $tenantId, array $filters = []): LengthAwarePaginator
    {
        $query = RegionalAlert::withoutGlobalScopes()
            ->where('tenant_id', $tenantId);

        if (! empty($filters['region_id'])) {
            $query->where('region_id', $filters['region_id']);
        }

        if (! empty($filters['severity'])) {
            $query->where('severity', $filters['severity']);
        }

        if (! empty($filters['acknowledged'])) {
            $query->where('acknowledged', filter_var($filters['acknowledged'], FILTER_VALIDATE_BOOLEAN));
        }

        return $query->orderByDesc('triggered_at')
            ->paginate((int) ($filters['per_page'] ?? 25));
    }

    /**
     * List cross-region incidents.
     *
     * @return LengthAwarePaginator<int, CrossRegionIncident>
     */
    public function listIncidents(int $tenantId, array $filters = []): LengthAwarePaginator
    {
        $query = CrossRegionIncident::withoutGlobalScopes()
            ->where('tenant_id', $tenantId);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['severity'])) {
            $query->where('severity', $filters['severity']);
        }

        return $query->orderByDesc('started_at')
            ->paginate((int) ($filters['per_page'] ?? 25));
    }

    /**
     * List capacity forecasts.
     *
     * @return LengthAwarePaginator<int, RegionalCapacityForecast>
     */
    public function listForecasts(int $tenantId, array $filters = []): LengthAwarePaginator
    {
        $query = RegionalCapacityForecast::withoutGlobalScopes()
            ->where('tenant_id', $tenantId);

        if (! empty($filters['region_id'])) {
            $query->where('region_id', $filters['region_id']);
        }

        if (! empty($filters['resource_type'])) {
            $query->where('resource_type', $filters['resource_type']);
        }

        if (! empty($filters['priority'])) {
            $query->where('priority', $filters['priority']);
        }

        return $query->orderBy('days_to_exhaustion')
            ->orderByDesc('forecasted_at')
            ->paginate((int) ($filters['per_page'] ?? 25));
    }

    /**
     * Get a regional dashboard roll-up.
     *
     * @return array<string, mixed>
     */
    public function getRegionalDashboard(int $tenantId): array
    {
        $regions = Region::active()->get();

        $regionData = [];
        $totalSubscribers = 0;
        $totalActive = 0;
        $totalOffline = 0;
        $totalMrr = 0.0;
        $totalAlerts = 0;
        $criticalAlerts = 0;

        foreach ($regions as $region) {
            $latestSnapshot = RegionalHealthSnapshot::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('region_id', $region->id)
                ->latest('captured_at')
                ->first();

            $openAlerts = RegionalAlert::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('region_id', $region->id)
                ->where('acknowledged', false)
                ->where('auto_resolved', false)
                ->count();

            $criticalRegionAlerts = RegionalAlert::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('region_id', $region->id)
                ->where('severity', 'critical')
                ->where('acknowledged', false)
                ->where('auto_resolved', false)
                ->count();

            $regionData[] = [
                'region_id' => $region->id,
                'region_name' => $region->name,
                'region_code' => $region->code,
                'latest_snapshot' => $latestSnapshot ? [
                    'captured_at' => $latestSnapshot->captured_at ? Carbon::parse($latestSnapshot->captured_at)->toISOString() : null,
                    'total_subscribers' => $latestSnapshot->total_subscribers,
                    'active_subscribers' => $latestSnapshot->active_subscribers,
                    'offline_subscribers' => $latestSnapshot->offline_subscribers,
                    'overall_availability_pct' => (float) $latestSnapshot->overall_availability_pct,
                    'avg_latency_ms' => (float) $latestSnapshot->avg_latency_ms,
                    'avg_packet_loss_pct' => (float) $latestSnapshot->avg_packet_loss_pct,
                    'bandwidth_utilization_pct' => (float) $latestSnapshot->bandwidth_utilization_pct,
                    'mrr_bdt' => (float) $latestSnapshot->mrr_bdt,
                    'active_alarms' => $latestSnapshot->active_alarms,
                    'critical_alarms' => $latestSnapshot->critical_alarms,
                ] : null,
                'open_alerts' => $openAlerts,
                'critical_alerts' => $criticalRegionAlerts,
                'status' => $this->determineRegionStatus($latestSnapshot, $openAlerts, $criticalRegionAlerts),
            ];

            if ($latestSnapshot) {
                $totalSubscribers += $latestSnapshot->total_subscribers;
                $totalActive += $latestSnapshot->active_subscribers;
                $totalOffline += $latestSnapshot->offline_subscribers;
                $totalMrr += (float) $latestSnapshot->mrr_bdt;
            }

            $totalAlerts += $openAlerts;
            $criticalAlerts += $criticalRegionAlerts;
        }

        return [
            'tenant_id' => $tenantId,
            'generated_at' => Carbon::now()->toISOString(),
            'summary' => [
                'total_regions' => $regions->count(),
                'total_subscribers' => $totalSubscribers,
                'total_active_subscribers' => $totalActive,
                'total_offline_subscribers' => $totalOffline,
                'total_mrr_bdt' => $totalMrr,
                'total_open_alerts' => $totalAlerts,
                'total_critical_alerts' => $criticalAlerts,
            ],
            'regions' => $regionData,
            'simulated' => true,
            'note' => 'Dashboard roll-up uses latest snapshots; wire live telemetry for real-time monitoring.',
        ];
    }

    /**
     * Determine region status from snapshot and alerts.
     */
    private function determineRegionStatus(?RegionalHealthSnapshot $snapshot, int $openAlerts, int $criticalAlerts): string
    {
        if ($snapshot === null) {
            return 'unknown';
        }

        if ($criticalAlerts > 0) {
            return 'critical';
        }

        if ($openAlerts > 0) {
            return 'degraded';
        }

        if ($snapshot->overall_availability_pct >= 99.9 && $snapshot->avg_latency_ms < 50) {
            return 'healthy';
        }

        if ($snapshot->overall_availability_pct >= 99.0) {
            return 'stable';
        }

        return 'degraded';
    }

    /**
     * Get recommended action based on utilization and exhaustion timeline.
     */
    private function getRecommendedAction(float $utilization, int $daysToExhaustion): string
    {
        if ($daysToExhaustion <= 30) {
            return 'Urgent: Plan capacity expansion immediately';
        }

        if ($daysToExhaustion <= 90) {
            return 'Schedule capacity expansion within 30 days';
        }

        if ($utilization > 80) {
            return 'Monitor closely; prepare expansion plans';
        }

        return 'No immediate action required';
    }

    /**
     * Get priority based on days to exhaustion.
     */
    private function getPriority(int $daysToExhaustion): string
    {
        if ($daysToExhaustion <= 30) {
            return 'critical';
        }

        if ($daysToExhaustion <= 90) {
            return 'high';
        }

        if ($daysToExhaustion <= 180) {
            return 'normal';
        }

        return 'low';
    }
}
