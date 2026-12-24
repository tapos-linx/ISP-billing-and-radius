<?php

declare(strict_types=1);

namespace App\Services\Network;

use App\Models\FaultCorrelation;
use App\Models\FaultCorrelationRule;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

/**
 * P2-3: Fault Correlation & Root Cause Analysis Service
 *
 * Correlates related network alarms into fault correlation events, evaluates
 * correlation rules, and surfaces probable root causes for NOC triage.
 * Correlation events are persisted from real input; rule-evaluation output is
 * clearly labeled as simulation until a live alarm feed is wired.
 */
class FaultCorrelationService
{
    /**
     * Create a fault correlation event from a set of related alarm IDs.
     *
     * @param  array{
     *     tenant_id: int,
     *     correlation_type?: string,
     *     source_alarm_ids?: list<string>,
     *     root_cause_alarm_id?: string|null,
     *     confidence_score?: float,
     *     affected_resources?: list<string>,
     *     ai_analysis?: string|null,
     * }  $data
     */
    public function correlate(int $tenantId, array $data): FaultCorrelation
    {
        $correlation = FaultCorrelation::withoutGlobalScopes()->create([
            'correlation_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'correlation_type' => $data['correlation_type'] ?? 'alarm_cluster',
            'source_alarm_ids' => $data['source_alarm_ids'] ?? [],
            'root_cause_alarm_id' => $data['root_cause_alarm_id'] ?? null,
            'confidence_score' => (float) ($data['confidence_score'] ?? 0.7500),
            'status' => 'open',
            'ai_analysis' => $data['ai_analysis'] ?? null,
            'affected_resources' => $data['affected_resources'] ?? [],
            'created_at' => Carbon::now(),
        ]);

        return $correlation;
    }

    /**
     * List fault correlations for a tenant with optional filtering.
     *
     * @return LengthAwarePaginator<int, FaultCorrelation>
     */
    public function listCorrelations(int $tenantId, array $filters = [])
    {
        $query = FaultCorrelation::withoutGlobalScopes()
            ->where('tenant_id', $tenantId);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['correlation_type'])) {
            $query->where('correlation_type', $filters['correlation_type']);
        }

        return $query->orderByDesc('created_at')
            ->paginate((int) ($filters['per_page'] ?? 25));
    }

    /**
     * Get a single correlation by ID (tenant-scoped).
     */
    public function getCorrelation(int $tenantId, string $correlationId): ?FaultCorrelation
    {
        return FaultCorrelation::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('correlation_id', $correlationId)
            ->first();
    }

    /**
     * Update the status of a correlation (open/investigating/resolved/false_positive).
     */
    public function updateStatus(int $tenantId, string $correlationId, string $status, int $userId): ?FaultCorrelation
    {
        $correlation = FaultCorrelation::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('correlation_id', $correlationId)
            ->first();

        if ($correlation === null) {
            return null;
        }

        $correlation->update([
            'status' => $status,
            'updated_at' => Carbon::now(),
        ]);

        return $correlation->fresh();
    }

    /**
     * Evaluate active correlation rules against recent alarms (simulation).
     *
     * Returns detected correlation candidates without persisting them, so the
     * NOC operator can review before creating correlation events.
     *
     * @return array<string, mixed>
     */
    public function evaluateRules(int $tenantId): array
    {
        $rules = FaultCorrelationRule::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->get();

        $candidates = [];

        foreach ($rules as $rule) {
            $candidates[] = [
                'rule_id' => $rule->rule_id,
                'rule_name' => $rule->name,
                'correlation_type' => $rule->correlation_type,
                'time_window_minutes' => (int) $rule->time_window_minutes,
                'min_occurrences' => (int) $rule->min_occurrences,
                'confidence_threshold' => (float) $rule->confidence_threshold,
                'simulated' => true,
                'note' => 'Simulated correlation candidate — integrate live alarm feed (OLT traps, RADIUS rejects) for production detection.',
            ];
        }

        return [
            'tenant_id' => $tenantId,
            'evaluated_at' => Carbon::now()->toISOString(),
            'rules_evaluated' => $rules->count(),
            'candidates' => $candidates,
        ];
    }
}
