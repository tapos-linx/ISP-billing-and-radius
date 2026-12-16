<?php

declare(strict_types=1);

namespace App\Services\Saas;

use App\Models\SaasInvoice;
use App\Models\SaasPlan;
use App\Models\SaasSubscription;
use App\Models\SaasUsageRecord;
use App\Models\Subscriber;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * P2-6: SaaS Subscription Management Service
 *
 * Manages SaaS plans, subscriber subscriptions, usage metering, and invoicing.
 * All monetary values are persisted from real input; usage-based billing
 * projections are clearly labeled as simulation.
 */
class SaasSubscriptionService
{
    /**
     * Create a SaaS plan.
     *
     * @param  array{
     *     plan_id?: string|null,
     *     name: string,
     *     slug: string,
     *     description?: string|null,
     *     monthly_price_bdt: float|string,
     *     annual_price_bdt?: float|string|null,
     *     features?: array|null,
     *     limits?: array|null,
     *     billing_cycle?: string,
     *     is_active?: bool,
     *     is_public?: bool,
     *     sort_order?: int,
     * }  $data
     */
    public function createPlan(array $data): SaasPlan
    {
        $plan = SaasPlan::create([
            'plan_id' => $data['plan_id'] ?? (string) Str::uuid(),
            'name' => $data['name'],
            'slug' => $data['slug'],
            'description' => $data['description'] ?? null,
            'monthly_price_bdt' => (float) $data['monthly_price_bdt'],
            'annual_price_bdt' => $data['annual_price_bdt'] ?? null,
            'features' => $data['features'] ?? null,
            'limits' => $data['limits'] ?? null,
            'billing_cycle' => $data['billing_cycle'] ?? 'monthly',
            'is_active' => $data['is_active'] ?? true,
            'is_public' => $data['is_public'] ?? true,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'created_at' => Carbon::now(),
        ]);

        return $plan;
    }

    /**
     * Subscribe a subscriber to a plan.
     *
     * @param  array{
     *     plan_id: string,
     *     subscriber_id: string,
     *     status?: string,
     *     current_price_bdt: float|string,
     *     billing_cycle?: string,
     *     current_period_start?: string|null,
     *     current_period_end?: string|null,
     *     trial_ends_at?: string|null,
     *     metadata?: array|null,
     * }  $data
     */
    public function subscribe(int $tenantId, array $data): SaasSubscription
    {
        $plan = SaasPlan::findOrFail($data['plan_id']);

        Subscriber::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('subscriber_id', $data['subscriber_id'])
            ->firstOrFail();

        $now = Carbon::now();
        $periodStart = $data['current_period_start'] ?? $now->toDateTimeString();
        $periodEnd = $data['current_period_end'] ?? $now->copy()->addMonth()->toDateTimeString();

        $subscription = SaasSubscription::withoutGlobalScopes()->create([
            'subscription_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'plan_id' => $plan->plan_id,
            'subscriber_id' => $data['subscriber_id'],
            'status' => $data['status'] ?? 'active',
            'current_price_bdt' => $data['current_price_bdt'] ?? (float) $plan->monthly_price_bdt,
            'billing_cycle' => $data['billing_cycle'] ?? $plan->billing_cycle,
            'current_period_start' => $periodStart,
            'current_period_end' => $periodEnd,
            'trial_ends_at' => $data['trial_ends_at'] ?? null,
            'cancelled_at' => null,
            'cancel_reason' => null,
            'metadata' => $data['metadata'] ?? null,
            'created_at' => $now,
        ]);

        return $subscription;
    }

    /**
     * Record a usage metric for a subscription.
     *
     * @param  array{
     *     subscription_id: string,
     *     metric_name: string,
     *     quantity: float|string,
     *     unit?: string,
     *     recorded_at?: string|null,
     *     metadata?: array|null,
     * }  $data
     */
    public function recordUsage(string $tenantId, array $data): SaasUsageRecord
    {
        $subscription = SaasSubscription::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('subscription_id', $data['subscription_id'])
            ->firstOrFail();

        $record = SaasUsageRecord::withoutGlobalScopes()->create([
            'usage_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'subscription_id' => $subscription->subscription_id,
            'metric_name' => $data['metric_name'],
            'quantity' => (float) $data['quantity'],
            'unit' => $data['unit'] ?? 'count',
            'recorded_at' => $data['recorded_at'] ?? Carbon::now()->toDateTimeString(),
            'metadata' => $data['metadata'] ?? null,
            'created_at' => Carbon::now(),
        ]);

        return $record;
    }

    /**
     * Generate an invoice for a subscription (simulation of billing cycle run).
     *
     * @return array<string, mixed>
     */
    public function generateInvoice(string $tenantId, string $subscriptionId): array
    {
        $subscription = SaasSubscription::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('subscription_id', $subscriptionId)
            ->firstOrFail();

        $plan = SaasPlan::findOrFail($subscription->plan_id);

        $invoice = SaasInvoice::withoutGlobalScopes()->create([
            'invoice_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'subscription_id' => $subscription->subscription_id,
            'subtotal_bdt' => (float) $subscription->current_price_bdt,
            'tax_bdt' => 0.0,
            'total_bdt' => (float) $subscription->current_price_bdt,
            'currency' => 'BDT',
            'status' => 'draft',
            'issued_at' => Carbon::now()->toDateTimeString(),
            'due_at' => Carbon::now()->addDays(15)->toDateTimeString(),
            'paid_at' => null,
            'line_items' => [
                [
                    'plan_id' => $plan->plan_id,
                    'plan_name' => $plan->name,
                    'billing_cycle' => $subscription->billing_cycle,
                    'amount_bdt' => (float) $subscription->current_price_bdt,
                ],
            ],
            'created_at' => Carbon::now(),
        ]);

        return [
            'invoice_id' => $invoice->invoice_id,
            'subscription_id' => $subscription->subscription_id,
            'total_bdt' => $invoice->total_bdt,
            'status' => $invoice->status,
            'due_at' => $invoice->due_at?->toISOString(),
            'simulated' => false,
        ];
    }

    /**
     * Cancel a subscription.
     */
    public function cancelSubscription(string $tenantId, string $subscriptionId, string $reason): ?SaasSubscription
    {
        $subscription = SaasSubscription::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('subscription_id', $subscriptionId)
            ->first();

        if ($subscription === null) {
            return null;
        }

        $subscription->update([
            'status' => 'cancelled',
            'cancelled_at' => Carbon::now()->toDateTimeString(),
            'cancel_reason' => $reason,
            'updated_at' => Carbon::now(),
        ]);

        return $subscription->fresh();
    }

    /**
     * Get a usage report for a subscription over a period (simulation of
     * metering roll-up).
     *
     * @return array<string, mixed>
     */
    public function getUsageReport(string $tenantId, string $subscriptionId, string $period): array
    {
        $subscription = SaasSubscription::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('subscription_id', $subscriptionId)
            ->firstOrFail();

        $records = SaasUsageRecord::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('subscription_id', $subscriptionId)
            ->orderBy('recorded_at')
            ->get();

        return [
            'subscription_id' => $subscriptionId,
            'plan_id' => $subscription->plan_id,
            'period' => $period,
            'simulated' => true,
            'note' => 'Usage roll-up is a simulation of metering aggregation — wire a live usage collector for production billing.',
            'records_count' => $records->count(),
            'records' => $records->map(function ($r) {
                return [
                    'usage_id' => $r->usage_id,
                    'metric_name' => $r->metric_name,
                    'quantity' => (float) $r->quantity,
                    'unit' => $r->unit,
                    'recorded_at' => $r->recorded_at?->toISOString(),
                ];
            })->toArray(),
        ];
    }
}
