<?php

declare(strict_types=1);

namespace App\Services\Fraud;

use App\Models\FraudCase;
use App\Models\FraudRiskScore;
use App\Models\FraudRule;
use App\Models\Subscriber;
use App\Models\VelocityCheck;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

/**
 * P2-8: Fraud Detection Service
 *
 * Evaluates subscriber risk using fraud rules and velocity checks, creates
 * investigation cases, and tracks risk scores. Risk scores are computed from
 * active rule definitions; rule-condition evaluation against a live event
 * stream is clearly labeled as simulation.
 */
class FraudDetectionService
{
    /**
     * Evaluate a subscriber's overall fraud risk score using active rules.
     *
     * @return array<string, mixed>
     */
    public function evaluateRisk(int $tenantId, string $subscriberId): array
    {
        $subscriber = Subscriber::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('subscriber_id', $subscriberId)
            ->first();

        if ($subscriber === null) {
            return ['subscriber_id' => $subscriberId, 'error' => 'Subscriber not found'];
        }

        $rules = FraudRule::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->get();

        $componentScores = [];
        $topFactors = [];
        $totalScore = 0.0;

        foreach ($rules as $rule) {
            $weight = (float) ($rule->risk_score_weight ?? 1.0);

            // Simulation: rule conditions are not evaluated against a live
            // event stream in this step; each rule contributes a baseline
            // weight so the score structure is deterministic and reviewable.
            $score = $weight;
            $componentScores[$rule->name] = [
                'rule_id' => $rule->rule_id,
                'rule_name' => $rule->name,
                'category' => $rule->category,
                'score' => $score,
                'weight' => $weight,
                'simulated' => true,
            ];
            $totalScore += $score;

            if ($score >= (float) ($rule->risk_score_weight ?? 1.0)) {
                $topFactors[] = [
                    'rule' => $rule->name,
                    'contribution' => $score,
                ];
            }
        }

        usort($topFactors, fn (array{contribution: float, rule: string} $a, array{contribution: float, rule: string} $b): int => (float) $b['contribution'] <=> (float) $a['contribution']);
        $topFactors = array_slice($topFactors, 0, 5);

        $riskLevel = match (true) {
            $totalScore >= 8.0 => 'critical',
            $totalScore >= 5.0 => 'high',
            $totalScore >= 2.5 => 'medium',
            default => 'low',
        };

        $riskScore = FraudRiskScore::withoutGlobalScopes()->updateOrCreate(
            ['tenant_id' => $tenantId, 'subscriber_id' => $subscriberId],
            [
                'score_id' => (string) Str::uuid(),
                'overall_score' => round($totalScore, 4),
                'component_scores' => $componentScores,
                'top_factors' => $topFactors,
                'risk_level' => $riskLevel,
                'calculated_at' => Carbon::now(),
                'created_at' => Carbon::now(),
            ]
        );

        return [
            'subscriber_id' => $subscriberId,
            'tenant_id' => $tenantId,
            'overall_score' => (float) $riskScore->overall_score,
            'risk_level' => $riskScore->risk_level,
            'component_scores' => $componentScores,
            'top_factors' => $topFactors,
            'calculated_at' => $riskScore->calculated_at?->toISOString(),
            'simulated' => true,
            'note' => 'Risk score computed from rule weights; wire live event/velocity data for production detection.',
        ];
    }

    /**
     * Create a fraud investigation case.
     *
     * @param  array{
     *     subscriber_id?: string|null,
     *     rule_id?: string|null,
     *     case_type: string,
     *     risk_score: float|string,
     *     status?: string,
     *     evidence?: array|null,
     *     triggered_rules?: array|null,
     *     investigator_notes?: string|null,
     *     assigned_to?: string|null,
     *     financial_impact_bdt?: float|string|null,
     * }  $data
     */
    public function createCase(int $tenantId, array $data): FraudCase
    {
        if (! empty($data['subscriber_id'])) {
            Subscriber::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('subscriber_id', $data['subscriber_id'])
                ->firstOrFail();
        }

        $case = FraudCase::withoutGlobalScopes()->create([
            'case_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'subscriber_id' => $data['subscriber_id'] ?? null,
            'rule_id' => $data['rule_id'] ?? null,
            'case_type' => $data['case_type'],
            'risk_score' => (float) ($data['risk_score'] ?? 0.0),
            'status' => $data['status'] ?? 'open',
            'evidence' => $data['evidence'] ?? null,
            'triggered_rules' => $data['triggered_rules'] ?? null,
            'investigator_notes' => $data['investigator_notes'] ?? null,
            'assigned_to' => $data['assigned_to'] ?? null,
            'resolved_at' => null,
            'resolution' => null,
            'financial_impact_bdt' => $data['financial_impact_bdt'] ?? 0.0,
            'created_at' => Carbon::now(),
        ]);

        return $case;
    }

    /**
     * Resolve a fraud case.
     */
    public function resolveCase(string $caseId, array $data, int $resolvedBy): ?FraudCase
    {
        $case = FraudCase::withoutGlobalScopes()->where('case_id', $caseId)->first();

        if ($case === null) {
            return null;
        }

        $case->update([
            'status' => $data['status'] ?? 'resolved',
            'resolution' => $data['resolution'] ?? null,
            'investigator_notes' => $data['investigator_notes'] ?? $case->investigator_notes,
            'resolved_at' => Carbon::now()->toDateTimeString(),
            'updated_at' => Carbon::now(),
        ]);

        return $case->fresh();
    }

    /**
     * Record/update a velocity check for a subscriber.
     *
     * @param  array{
     *     subscriber_id: string,
     *     check_type: string,
     *     count: int,
     *     time_window_minutes: int,
     *     threshold: float|string,
     *     window_start: string,
     *     window_end: string,
     * }  $data
     */
    public function recordVelocityCheck(int $tenantId, array $data): VelocityCheck
    {
        Subscriber::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('subscriber_id', $data['subscriber_id'])
            ->firstOrFail();

        $exceeded = (int) $data['count'] > (float) $data['threshold'];

        $check = VelocityCheck::withoutGlobalScopes()->create([
            'check_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'subscriber_id' => $data['subscriber_id'],
            'check_type' => $data['check_type'],
            'count' => (int) $data['count'],
            'time_window_minutes' => (int) $data['time_window_minutes'],
            'threshold' => (float) $data['threshold'],
            'exceeded' => $exceeded,
            'window_start' => $data['window_start'],
            'window_end' => $data['window_end'],
            'created_at' => Carbon::now(),
        ]);

        return $check;
    }

    /**
     * List open fraud cases for a tenant.
     *
     * @return LengthAwarePaginator<int, FraudCase>
     */
    public function listOpenCases(int $tenantId, array $filters = [])
    {
        $query = FraudCase::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('status', 'open');

        if (! empty($filters['case_type'])) {
            $query->where('case_type', $filters['case_type']);
        }

        return $query->orderByDesc('risk_score')
            ->orderByDesc('created_at')
            ->paginate((int) ($filters['per_page'] ?? 25));
    }
}
