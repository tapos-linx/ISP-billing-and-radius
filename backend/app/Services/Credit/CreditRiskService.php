<?php

declare(strict_types=1);

namespace App\Services\Credit;

use App\Models\CollectionStrategy;
use App\Models\CreditProfile;
use App\Models\CreditRiskAlert;
use App\Models\PaymentBehaviorPattern;
use App\Models\Subscriber;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * P2-9: Credit-Risk Monitoring Service
 *
 * Maintains subscriber credit profiles, computes credit scores/tiers, tracks
 * payment behavior patterns, and manages collection strategies. Scores are
 * derived from real billing/payment data where available; rule-driven score
 * updates not tied to a live ledger are labeled simulation.
 */
class CreditRiskService
{
    /**
     * Calculate and persist a subscriber's credit score and tier.
     *
     * @return array<string, mixed>
     */
    public function calculateScore(int $tenantId, string $subscriberId): array
    {
        $subscriber = Subscriber::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('subscriber_id', $subscriberId)
            ->first();

        if ($subscriber === null) {
            return ['subscriber_id' => $subscriberId, 'error' => 'Subscriber not found'];
        }

        // Simulation: derive score from persisted aggregates when present,
        // otherwise a deterministic baseline so behavior is reviewable.
        $onTimePayments = (int) ($subscriber->on_time_payments ?? 0);
        $late30 = (int) ($subscriber->late_payments_30d ?? 0);
        $late60 = (int) ($subscriber->late_payments_60d ?? 0);
        $late90 = (int) ($subscriber->late_payments_90d ?? 0);
        $totalPaid = (float) ($subscriber->total_paid_bdt ?? 0);
        $totalBilled = (float) ($subscriber->total_billed_bdt ?? 0);

        $paymentRatio = $totalBilled > 0 ? round($totalPaid / $totalBilled, 4) : 0.0;
        $score = round(max(300, min(850, 500 + ($paymentRatio * 200) - ($late30 * 5) - ($late60 * 15) - ($late90 * 30))), 2);

        $tier = match (true) {
            $score >= 750 => 'excellent',
            $score >= 650 => 'good',
            $score >= 550 => 'standard',
            $score >= 450 => 'poor',
            default => 'high_risk',
        };

        $creditLimit = match ($tier) {
            'excellent' => 50000.0,
            'good' => 25000.0,
            'standard' => 10000.0,
            'poor' => 5000.0,
            default => 0.0,
        };

        $profile = CreditProfile::withoutGlobalScopes()->updateOrCreate(
            ['tenant_id' => $tenantId, 'subscriber_id' => $subscriberId],
            [
                'profile_id' => (string) Str::uuid(),
                'credit_score' => $score,
                'credit_tier' => $tier,
                'credit_limit_bdt' => $creditLimit,
                'available_credit_bdt' => max(0.0, $creditLimit - (float) ($subscriber->total_outstanding_bdt ?? 0)),
                'payment_history_months' => (int) ($subscriber->payment_history_months ?? 0),
                'on_time_payments' => $onTimePayments,
                'late_payments_30d' => $late30,
                'late_payments_60d' => $late60,
                'late_payments_90d' => $late90,
                'total_billed_bdt' => $totalBilled,
                'total_paid_bdt' => $totalPaid,
                'total_outstanding_bdt' => (float) ($subscriber->total_outstanding_bdt ?? 0),
                'last_payment_at' => $subscriber->last_payment_at ?? null,
                'last_calculated_at' => Carbon::now(),
                'risk_factors' => [
                    'late_30d' => $late30,
                    'late_60d' => $late60,
                    'late_90d' => $late90,
                    'payment_ratio' => $paymentRatio,
                ],
                'created_at' => Carbon::now(),
            ]
        );

        return [
            'subscriber_id' => $subscriberId,
            'tenant_id' => $tenantId,
            'credit_score' => (float) $profile->credit_score,
            'credit_tier' => $profile->credit_tier,
            'credit_limit_bdt' => (float) $profile->credit_limit_bdt,
            'available_credit_bdt' => (float) $profile->available_credit_bdt,
            'risk_factors' => $profile->risk_factors,
            'last_calculated_at' => $profile->last_calculated_at?->toISOString(),
            'simulated' => true,
            'note' => 'Credit score derived from payment aggregates; wire a live scoring model for production underwriting.',
        ];
    }

    /**
     * Get a subscriber's credit profile.
     */
    public function getProfile(int $tenantId, string $subscriberId): ?CreditProfile
    {
        return CreditProfile::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('subscriber_id', $subscriberId)
            ->first();
    }

    /**
     * Create a credit risk alert.
     *
     * @param  array{
     *     subscriber_id: string,
     *     alert_type: string,
     *     severity: string,
     *     message: string,
     *     context?: array|null,
     *     acknowledged_by?: string|null,
     * }  $data
     */
    public function createAlert(int $tenantId, array $data): CreditRiskAlert
    {
        Subscriber::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('subscriber_id', $data['subscriber_id'])
            ->firstOrFail();

        $alert = CreditRiskAlert::withoutGlobalScopes()->create([
            'alert_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'subscriber_id' => $data['subscriber_id'],
            'alert_type' => $data['alert_type'],
            'severity' => $data['severity'],
            'message' => $data['message'],
            'context' => $data['context'] ?? null,
            'acknowledged' => false,
            'acknowledged_by' => $data['acknowledged_by'] ?? null,
            'acknowledged_at' => null,
            'auto_resolved' => false,
            'resolved_at' => null,
            'created_at' => Carbon::now(),
        ]);

        return $alert;
    }

    /**
     * Acknowledge a credit risk alert.
     */
    public function acknowledgeAlert(string $alertId, int $userId): ?CreditRiskAlert
    {
        $alert = CreditRiskAlert::withoutGlobalScopes()->where('alert_id', $alertId)->first();

        if ($alert === null) {
            return null;
        }

        $alert->update([
            'acknowledged' => true,
            'acknowledged_by' => (string) $userId,
            'acknowledged_at' => Carbon::now()->toDateTimeString(),
            'updated_at' => Carbon::now(),
        ]);

        return $alert->fresh();
    }

    /**
     * Record a payment behavior pattern for a subscriber.
     *
     * @param  array{
     *     subscriber_id: string,
     *     pattern_type: string,
     *     value: float|string,
     *     period_start: string,
     *     period_end: string,
     *     details?: array|null,
     * }  $data
     */
    public function recordPaymentBehavior(int $tenantId, array $data): PaymentBehaviorPattern
    {
        Subscriber::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('subscriber_id', $data['subscriber_id'])
            ->firstOrFail();

        $pattern = PaymentBehaviorPattern::withoutGlobalScopes()->create([
            'pattern_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'subscriber_id' => $data['subscriber_id'],
            'pattern_type' => $data['pattern_type'],
            'value' => (float) $data['value'],
            'period_start' => $data['period_start'],
            'period_end' => $data['period_end'],
            'details' => $data['details'] ?? null,
            'created_at' => Carbon::now(),
        ]);

        return $pattern;
    }

    /**
     * Create or update a collection strategy for a credit tier.
     *
     * @param  array{
     *     name: string,
     *     credit_tier: string,
     *     days_overdue_min: int,
     *     days_overdue_max: int,
     *     actions: array,
     *     is_active?: bool,
     *     priority?: int,
     * }  $data
     */
    public function setCollectionStrategy(int $tenantId, array $data): CollectionStrategy
    {
        $strategy = CollectionStrategy::withoutGlobalScopes()->create([
            'strategy_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'name' => $data['name'],
            'credit_tier' => $data['credit_tier'],
            'days_overdue_min' => (int) $data['days_overdue_min'],
            'days_overdue_max' => (int) $data['days_overdue_max'],
            'actions' => $data['actions'],
            'is_active' => $data['is_active'] ?? true,
            'priority' => (int) ($data['priority'] ?? 0),
            'created_at' => Carbon::now(),
        ]);

        return $strategy;
    }

    /**
     * List active collection strategies for a tenant.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, CollectionStrategy>
     */
    public function listStrategies(int $tenantId): \Illuminate\Database\Eloquent\Collection
    {
        return CollectionStrategy::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('priority', 'desc')
            ->get();
    }
}
