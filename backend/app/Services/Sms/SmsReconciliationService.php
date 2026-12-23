<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Models\SmsDelivery;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * SMS Reconciliation Service
 *
 * Handles reconciliation of SMS deliveries with carrier reports.
 * This service can be called periodically via cron to process
 * delivery status reports from SMS carriers/gateways.
 */
class SmsReconciliationService
{
    /**
     * Reconcile SMS deliveries with carrier reports.
     *
     * @param  array  $carrierReports  Raw reports from carrier
     * @return int Number of deliveries reconciled
     */
    public function reconcile(array $carrierReports): int
    {
        $reconciled = 0;

        foreach ($carrierReports as $report) {
            $delivery = SmsDelivery::where('gateway_message_id', $report['message_id'] ?? null)
                ->first();

            if ($delivery) {
                if ($report['status'] === 'delivered') {
                    $delivery->markAsDelivered();
                } elseif ($report['status'] === 'failed') {
                    $delivery->markAsFailed($report['error'] ?? 'Carrier reported failure');
                } elseif ($report['status'] === 'sent') {
                    $delivery->markAsSent();
                }

                $reconciled++;
            }
        }

        return $reconciled;
    }

    /**
     * Process a batch of carrier reports with error handling.
     *
     * @param  array  $carrierReports  Raw reports from carrier
     * @return array{reconciled: int, failed: int} Reconciliation results
     */
    public function processBatch(array $carrierReports): array
    {
        $reconciled = 0;
        $failed = 0;

        foreach ($carrierReports as $report) {
            try {
                $count = $this->reconcile([$report]);
                $reconciled += $count;
            } catch (\Throwable $e) {
                Log::error('SMS reconciliation failed for report', [
                    'message_id' => $report['message_id'] ?? 'unknown',
                    'error' => $e->getMessage(),
                ]);
                $failed++;
            }
        }

        return [
            'reconciled' => $reconciled,
            'failed' => $failed,
        ];
    }

    /**
     * Get statistics on SMS deliveries that need reconciliation.
     *
     * @return array{pending: int, failed: int, sent: int, total: int}
     */
    public function getReconciliationStatistics(): array
    {
        $query = SmsDelivery::query();

        $pending = $query->where('status', 'queued')->count();
        $failed = $query->where('status', 'failed')->count();
        $sent = $query->where('status', 'sent')->count();
        $total = $query->count();

        return [
            'pending' => $pending,
            'failed' => $failed,
            'sent' => $sent,
            'total' => $total,
        ];
    }

    /**
     * Get failed deliveries that still can be retried.
     *
     * @return Collection<SmsDelivery>
     */
    public function getRetryableDeliveries(): Collection
    {
        return SmsDelivery::where('status', 'failed')
            ->where('attempts', '<', 'max_attempts')
            ->orderBy('attempts', 'asc')
            ->get();
    }
}
