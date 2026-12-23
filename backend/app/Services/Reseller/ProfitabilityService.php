<?php

declare(strict_types=1);

namespace App\Services\Reseller;

use App\Models\ResellerTransaction;
use App\Models\ResellerWallet;
use App\Models\Subscriber;
use App\Services\Tenant\TenantContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Phase 6: Reseller Profitability & Commission Service
 *
 * Provides reseller profitability analytics, commission rate tracking,
 * transaction-based commission calculation, and monthly/quarterly/annual
 * reporting with payout history.
 */
class ProfitabilityService
{
    private function requireTenantId(): int
    {
        $tenantId = app(TenantContext::class)->getTenantId();
        if ($tenantId === null || $tenantId <= 0) {
            throw new RuntimeException('Tenant context is required for profitability reporting.');
        }

        return $tenantId;
    }

    /**
     * Get profitability summary for a reseller wallet over a period.
     *
     * @return array{wallet_id: string, reseller_id: int, commission_rate_pct: float, total_volume_bdt: float, total_commission_bdt: float, net_revenue_bdt: float, transaction_count: int}
     */
    public function getProfitabilitySummary(
        string $walletId,
        ?Carbon $from = null,
        ?Carbon $to = null
    ): array {
        $tenantId = $this->requireTenantId();

        $wallet = ResellerWallet::withoutGlobalScopes()->where('wallet_id', $walletId)->first();

        if (! $wallet) {
            return [
                'wallet_id' => $walletId,
                'reseller_id' => 0,
                'commission_rate_pct' => 0.0,
                'total_volume_bdt' => 0.0,
                'total_commission_bdt' => 0.0,
                'net_revenue_bdt' => 0.0,
                'transaction_count' => 0,
            ];
        }

        $query = ResellerTransaction::withoutGlobalScopes()
            ->where('wallet_id', $walletId)
            ->where('type', 'activation_debit');

        if ($from) {
            $query->where('created_at', '>=', $from);
        }
        if ($to) {
            $query->where('created_at', '<=', $to);
        }

        $transactions = $query->get();

        $totalVolume = $transactions->sum('amount_bdt');
        $totalCommission = 0.0;

        foreach ($transactions as $tx) {
            $commission = round(
                ($tx->amount_bdt / ($wallet->commission_rate_pct / 100.0 + 1)),
                2
            );
            $totalCommission += $commission;
        }

        $netRevenue = round($totalVolume - $totalCommission, 2);

        return [
            'wallet_id' => $walletId,
            'reseller_id' => (int) $wallet->reseller_id,
            'commission_rate_pct' => (float) $wallet->commission_rate_pct,
            'total_volume_bdt' => round($totalVolume, 2),
            'total_commission_bdt' => round($totalCommission, 2),
            'net_revenue_bdt' => $netRevenue,
            'transaction_count' => $transactions->count(),
        ];
    }

    /**
     * Get commission breakdown by subscriber for a reseller over a period.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getCommissionBySubscriber(
        string $walletId,
        ?Carbon $from = null,
        ?Carbon $to = null
    ): array {
        $tenantId = $this->requireTenantId();

        $wallet = ResellerWallet::withoutGlobalScopes()->where('wallet_id', $walletId)->first();

        if (! $wallet) {
            return [];
        }

        $query = ResellerTransaction::withoutGlobalScopes()
            ->where('wallet_id', $walletId)
            ->where('type', 'activation_debit')
            ->select('reference_id as subscriber_id', DB::raw('SUM(amount_bdt) as volume_bdt'))
            ->groupBy('reference_id');

        if ($from) {
            $query->where('created_at', '>=', $from);
        }
        if ($to) {
            $query->where('created_at', '<=', $to);
        }

        $rows = $query->get();
        $commissionRate = (float) $wallet->commission_rate_pct;

        $result = [];
        foreach ($rows as $row) {
            $volume = (float) $row->volume_bdt;
            $commission = round($volume * ($commissionRate / 100.0), 2);
            $net = round($volume - $commission, 2);

            $result[] = [
                'subscriber_id' => (string) $row->subscriber_id,
                'volume_bdt' => round($volume, 2),
                'commission_bdt' => $commission,
                'net_revenue_bdt' => $net,
            ];
        }

        return $result;
    }

    /**
     * Get monthly profitability trend for a reseller (last N months).
     *
     * @return array<int, array{month: string, volume_bdt: float, commission_bdt: float}>
     */
    public function getMonthlyTrend(string $walletId, int $months = 6): array
    {
        $tenantId = $this->requireTenantId();

        $wallet = ResellerWallet::withoutGlobalScopes()->where('wallet_id', $walletId)->first();

        if (! $wallet) {
            return [];
        }

        $commissionRate = (float) $wallet->commission_rate_pct;
        $trend = [];

        for ($i = $months - 1; $i >= 0; $i--) {
            $month = Carbon::now()->subMonths($i)->startOfMonth();
            $nextMonth = $month->copy()->addMonth();

            $volume = ResellerTransaction::withoutGlobalScopes()
                ->where('wallet_id', $walletId)
                ->where('type', 'activation_debit')
                ->where('created_at', '>=', $month)
                ->where('created_at', '<', $nextMonth)
                ->sum('amount_bdt');

            $volume = (float) $volume;
            $commission = round($volume * ($commissionRate / 100.0), 2);

            $trend[] = [
                'month' => $month->format('Y-m'),
                'volume_bdt' => round($volume, 2),
                'commission_bdt' => $commission,
            ];
        }

        return $trend;
    }

    /**
     * Get all reseller wallets with profitability summaries for a tenant.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAllResellerProfitability(?Carbon $from = null, ?Carbon $to = null): array
    {
        $tenantId = $this->requireTenantId();

        $wallets = ResellerWallet::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->get();

        return $wallets->map(function (ResellerWallet $wallet) use ($from, $to): array {
            return $this->getProfitabilitySummary($wallet->wallet_id, $from, $to);
        })->toArray();
    }
}
