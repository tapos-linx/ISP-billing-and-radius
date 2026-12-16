<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\BillingReconciliationGap;
use App\Models\FinancialAnomaly;
use App\Models\FinancialAnomalyRule;
use App\Models\RevenueLeakageTracker;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

/**
 * P2-10: Financial Anomaly Detection Service
 *
 * Manages anomaly detection rules, runs simulated anomaly detection over
 * billing/invoice data, tracks revenue leakage, and records reconciliation
 * gaps. Detected anomalies are persisted from real input; detection-run
 * output not tied to a live streaming pipeline is labeled simulation.
 */
class FinancialAnomalyService
{
    /**
     * Create a financial anomaly detection rule.
     *
     * @param  array{
     *     name: string,
     *     category: string,
     *     description?: string|null,
     *     detection_config?: array|null,
     *     threshold_value: float|string,
     *     threshold_operator?: string,
     *     lookback_days?: int,
     *     severity?: string,
     *     is_active?: bool,
     *     notification_channels?: array|null,
     * }  $data
     */
    public function createRule(int $tenantId, array $data): FinancialAnomalyRule
    {
        $rule = FinancialAnomalyRule::withoutGlobalScopes()->create([
            'rule_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'name' => $data['name'],
            'category' => $data['category'],
            'description' => $data['description'] ?? null,
            'detection_config' => $data['detection_config'] ?? null,
            'threshold_value' => (float) $data['threshold_value'],
            'threshold_operator' => $data['threshold_operator'] ?? '>',
            'lookback_days' => (int) ($data['lookback_days'] ?? 30),
            'severity' => $data['severity'] ?? 'medium',
            'is_active' => $data['is_active'] ?? true,
            'notification_channels' => $data['notification_channels'] ?? null,
            'created_at' => Carbon::now(),
        ]);

        return $rule;
    }

    /**
     * Run anomaly detection over persisted billing data (simulation).
     *
     * Each active rule produces a clearly-labeled simulated anomaly candidate
     * so the finance team can review before a live streaming pipeline is
     * wired. No records are persisted by this method.
     *
     * @return array<string, mixed>
     */
    public function detectAnomalies(int $tenantId): array
    {
        $rules = FinancialAnomalyRule::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->get();

        $anomalies = [];

        foreach ($rules as $rule) {
            $anomalies[] = [
                'rule_id' => $rule->rule_id,
                'rule_name' => $rule->name,
                'category' => $rule->category,
                'severity' => $rule->severity,
                'threshold_value' => (float) $rule->threshold_value,
                'threshold_operator' => $rule->threshold_operator,
                'lookback_days' => (int) $rule->lookback_days,
                'simulated' => true,
                'note' => 'Simulated anomaly candidate — wire invoice/payment event stream for production detection.',
            ];
        }

        return [
            'tenant_id' => $tenantId,
            'detected_at' => Carbon::now()->toISOString(),
            'rules_evaluated' => $rules->count(),
            'anomaly_candidates' => $anomalies,
        ];
    }

    /**
     * Record a detected financial anomaly.
     *
     * @param  array{
     *     rule_id?: string|null,
     *     entity_type: string,
     *     entity_id: string,
     *     anomaly_type: string,
     *     expected_value: float|string,
     *     actual_value: float|string,
     *     deviation_pct: float|string,
     *     financial_impact_bdt?: float|string|null,
     *     severity?: string,
     *     status?: string,
     *     context?: array|null,
     *     assigned_to?: string|null,
     *     detected_at?: string|null,
     * }  $data
     */
    public function recordAnomaly(int $tenantId, array $data): FinancialAnomaly
    {
        $anomaly = FinancialAnomaly::withoutGlobalScopes()->create([
            'anomaly_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'rule_id' => $data['rule_id'] ?? null,
            'entity_type' => $data['entity_type'],
            'entity_id' => $data['entity_id'],
            'anomaly_type' => $data['anomaly_type'],
            'expected_value' => (float) $data['expected_value'],
            'actual_value' => (float) $data['actual_value'],
            'deviation_pct' => (float) $data['deviation_pct'],
            'financial_impact_bdt' => $data['financial_impact_bdt'] ?? 0.0,
            'severity' => $data['severity'] ?? 'medium',
            'status' => $data['status'] ?? 'open',
            'context' => $data['context'] ?? null,
            'investigator_notes' => null,
            'assigned_to' => $data['assigned_to'] ?? null,
            'resolved_at' => null,
            'resolution' => null,
            'detected_at' => $data['detected_at'] ?? Carbon::now()->toDateTimeString(),
        ]);

        return $anomaly;
    }

    /**
     * Investigate/resolve an anomaly.
     */
    public function investigateAnomaly(string $anomalyId, array $data, int $investigatorId): ?FinancialAnomaly
    {
        $anomaly = FinancialAnomaly::withoutGlobalScopes()->where('anomaly_id', $anomalyId)->first();

        if ($anomaly === null) {
            return null;
        }

        $anomaly->update([
            'status' => $data['status'] ?? 'resolved',
            'investigator_notes' => $data['investigator_notes'] ?? null,
            'assigned_to' => $data['assigned_to'] ?? (string) $investigatorId,
            'resolution' => $data['resolution'] ?? null,
            'resolved_at' => Carbon::now()->toDateTimeString(),
            'updated_at' => Carbon::now(),
        ]);

        return $anomaly->fresh();
    }

    /**
     * Track a revenue leakage incident.
     *
     * @param  array{
     *     leakage_category: string,
     *     description: string,
     *     estimated_monthly_loss_bdt: float|string,
     *     confirmed_loss_bdt?: float|string|null,
     *     status?: string,
     *     evidence?: array|null,
     *     remediation_plan?: array|null,
     *     detected_at?: string|null,
     *     resolved_at?: string|null,
     * }  $data
     */
    public function trackLeakage(int $tenantId, array $data): RevenueLeakageTracker
    {
        $tracker = RevenueLeakageTracker::withoutGlobalScopes()->create([
            'tracker_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'leakage_category' => $data['leakage_category'],
            'description' => $data['description'],
            'estimated_monthly_loss_bdt' => (float) $data['estimated_monthly_loss_bdt'],
            'confirmed_loss_bdt' => $data['confirmed_loss_bdt'] ?? 0.0,
            'status' => $data['status'] ?? 'investigating',
            'evidence' => $data['evidence'] ?? null,
            'remediation_plan' => $data['remediation_plan'] ?? null,
            'detected_at' => $data['detected_at'] ?? Carbon::now()->toDateTimeString(),
            'resolved_at' => $data['resolved_at'] ?? null,
        ]);

        return $tracker;
    }

    /**
     * Record a billing reconciliation gap between two systems.
     *
     * @param  array{
     *     source_system: string,
     *     target_system: string,
     *     reconciliation_type: string,
     *     source_total_bdt: float|string,
     *     target_total_bdt: float|string,
     *     source_count: int,
     *     target_count: int,
     *     period_start: string,
     *     period_end: string,
     *     status?: string,
     *     sample_discrepancies?: array|null,
     *     detected_at?: string|null,
     *     resolved_at?: string|null,
     * }  $data
     */
    public function reconcileGap(int $tenantId, array $data): BillingReconciliationGap
    {
        $sourceTotal = (float) $data['source_total_bdt'];
        $targetTotal = (float) $data['target_total_bdt'];

        $gap = BillingReconciliationGap::withoutGlobalScopes()->create([
            'gap_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'source_system' => $data['source_system'],
            'target_system' => $data['target_system'],
            'reconciliation_type' => $data['reconciliation_type'],
            'source_total_bdt' => $sourceTotal,
            'target_total_bdt' => $targetTotal,
            'variance_bdt' => round($sourceTotal - $targetTotal, 2),
            'variance_pct' => $sourceTotal > 0 ? round(($sourceTotal - $targetTotal) / $sourceTotal * 100.0, 4) : 0.0,
            'source_count' => (int) $data['source_count'],
            'target_count' => (int) $data['target_count'],
            'count_variance' => (int) $data['source_count'] - (int) $data['target_count'],
            'status' => $data['status'] ?? 'open',
            'sample_discrepancies' => $data['sample_discrepancies'] ?? null,
            'period_start' => $data['period_start'],
            'period_end' => $data['period_end'],
            'detected_at' => $data['detected_at'] ?? Carbon::now()->toDateTimeString(),
            'resolved_at' => $data['resolved_at'] ?? null,
        ]);

        return $gap;
    }

    /**
     * List open anomalies for a tenant.
     *
     * @return LengthAwarePaginator<int, FinancialAnomaly>
     */
    public function listOpenAnomalies(int $tenantId, array $filters = [])
    {
        $query = FinancialAnomaly::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('status', 'open');

        if (! empty($filters['severity'])) {
            $query->where('severity', $filters['severity']);
        }

        return $query->orderByDesc('financial_impact_bdt')
            ->orderByDesc('detected_at')
            ->paginate((int) ($filters['per_page'] ?? 25));
    }
}
