<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\EmailDelivery;
use App\Models\SmsDelivery;
use App\Services\Email\EmailDeliveryService;
use App\Services\Sms\SmsDeliveryService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Notification Reconciliation Service
 *
 * Handles reconciliation of all notification deliveries (SMS, Email, WhatsApp, Push)
 * with carrier/gateway reports. This service can be called periodically via cron
 * to process delivery status reports from various providers.
 */
class NotificationReconciliationService
{
    /**
     * Reconcile SMS deliveries with carrier reports.
     *
     * @param  array  $carrierReports  Raw reports from carrier
     * @return int Number of deliveries reconciled
     */
    public function reconcileSms(array $carrierReports): int
    {
        $reconciled = 0;

        foreach ($carrierReports as $report) {
            $delivery = SmsDelivery::where('gateway_message_id', $report['message_id'] ?? null)
                ->first();

            if ($delivery) {
                $newStatus = $report['status'];

                match ($newStatus) {
                    'delivered' => $delivery->markAsDelivered(),
                    'failed' => $delivery->markAsFailed($report['error'] ?? 'Carrier reported failure'),
                    'sent' => $delivery->markAsSent(),
                    default => null,
                };

                $reconciled++;
            }
        }

        return $reconciled;
    }

    /**
     * Reconcile email deliveries with SMTP/gateway reports.
     *
     * @param  array  $smtpReports  Raw reports from SMTP/gateway
     * @return int Number of deliveries reconciled
     */
    public function reconcileEmail(array $smtpReports): int
    {
        $reconciled = 0;

        foreach ($smtpReports as $report) {
            $delivery = EmailDelivery::where('gateway_message_id', $report['message_id'] ?? null)
                ->first();

            if ($delivery) {
                $newStatus = $report['status'];

                match ($newStatus) {
                    'delivered', 'sent' => $delivery->markAsDelivered(),
                    'failed', 'bounced', 'rejected' => $delivery->markAsFailed($report['error'] ?? 'Gateway reported failure'),
                    default => null,
                };

                $reconciled++;
            }
        }

        return $reconciled;
    }

    /**
     * Reconcile WhatsApp deliveries with Meta WhatsApp Cloud API reports.
     *
     * @param  array  $whatsappReports  Raw reports from WhatsApp
     * @return int Number of deliveries reconciled
     */
    public function reconcileWhatsApp(array $whatsappReports): int
    {
        $reconciled = 0;

        foreach ($whatsappReports as $report) {
            // WhatsApp webhook sends status updates to a webhook endpoint
            // We store the message_id in notification_logs.external_id
            $log = DB::table('notification_logs')
                ->where('external_id', $report['message_id'] ?? null)
                ->where('channel', 'whatsapp')
                ->first();

            if (is_object($log) && property_exists($log, 'id')) {
                $newStatus = $report['status'] ?? '';

                $statusMap = [
                    'sent' => 'sent',
                    'delivered' => 'delivered',
                    'read' => 'read',
                    'failed' => 'failed',
                ];

                $mappedStatus = $statusMap[$newStatus] ?? $newStatus;

                DB::table('notification_logs')
                    ->where('id', $log->id)
                    ->update([
                        'status' => $mappedStatus,
                        'error_message' => $report['error'] ?? null,
                        'updated_at' => now(),
                    ]);

                $reconciled++;
            }
        }

        return $reconciled;
    }

    /**
     * Reconcile push notification deliveries with provider reports (Firebase, etc.).
     *
     * @param  array  $pushReports  Raw reports from push provider
     * @return int Number of deliveries reconciled
     */
    public function reconcilePush(array $pushReports): int
    {
        $reconciled = 0;

        foreach ($pushReports as $report) {
            $log = DB::table('notification_logs')
                ->where('external_id', $report['message_id'] ?? null)
                ->where('channel', 'push')
                ->first();

            if (is_object($log) && property_exists($log, 'id')) {
                $newStatus = $report['status'] ?? '';

                $statusMap = [
                    'sent' => 'sent',
                    'delivered' => 'delivered',
                    'opened' => 'opened',
                    'failed' => 'failed',
                ];

                $mappedStatus = $statusMap[$newStatus] ?? $newStatus;

                DB::table('notification_logs')
                    ->where('id', $log->id)
                    ->update([
                        'status' => $mappedStatus,
                        'error_message' => $report['error'] ?? null,
                        'updated_at' => now(),
                    ]);

                $reconciled++;
            }
        }

        return $reconciled;
    }

    /**
     * Process a batch of carrier/gateway reports for a specific channel.
     *
     * @param  string  $channel  Channel type (sms, email, whatsapp, push)
     * @param  array  $reports  Raw reports from provider
     * @return array{reconciled: int, failed: int} Reconciliation results
     */
    public function processBatch(string $channel, array $reports): array
    {
        $reconciled = 0;
        $failed = 0;

        foreach ($reports as $report) {
            try {
                $count = match ($channel) {
                    'sms' => $this->reconcileSms([$report]),
                    'email' => $this->reconcileEmail([$report]),
                    'whatsapp' => $this->reconcileWhatsApp([$report]),
                    'push' => $this->reconcilePush([$report]),
                    default => 0,
                };

                $reconciled += $count;
            } catch (\Throwable $e) {
                Log::error("Notification reconciliation failed for {$channel}", [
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
     * Get statistics on all notification deliveries that need reconciliation.
     *
     * @return array{sms: array, email: array, whatsapp: array, push: array}
     */
    public function getReconciliationStatistics(): array
    {
        return [
            'sms' => [
                'pending' => SmsDelivery::where('status', 'queued')->count(),
                'failed' => SmsDelivery::where('status', 'failed')->count(),
                'sent' => SmsDelivery::where('status', 'sent')->count(),
                'total' => SmsDelivery::count(),
            ],
            'email' => [
                'pending' => EmailDelivery::where('status', 'queued')->count(),
                'failed' => EmailDelivery::where('status', 'failed')->count(),
                'sent' => EmailDelivery::where('status', 'sent')->count(),
                'total' => EmailDelivery::count(),
            ],
            'whatsapp' => [
                'pending' => DB::table('notification_logs')
                    ->where('channel', 'whatsapp')
                    ->where('status', 'queued')->count(),
                'failed' => DB::table('notification_logs')
                    ->where('channel', 'whatsapp')
                    ->where('status', 'failed')->count(),
                'sent' => DB::table('notification_logs')
                    ->where('channel', 'whatsapp')
                    ->where('status', 'sent')->count(),
                'total' => DB::table('notification_logs')
                    ->where('channel', 'whatsapp')->count(),
            ],
            'push' => [
                'pending' => DB::table('notification_logs')
                    ->where('channel', 'push')
                    ->where('status', 'queued')->count(),
                'failed' => DB::table('notification_logs')
                    ->where('channel', 'push')
                    ->where('status', 'failed')->count(),
                'sent' => DB::table('notification_logs')
                    ->where('channel', 'push')
                    ->where('status', 'sent')->count(),
                'total' => DB::table('notification_logs')
                    ->where('channel', 'push')->count(),
            ],
        ];
    }

    /**
     * Get failed deliveries that still can be retried across all channels.
     *
     * @return array{sms: Collection<int, SmsDelivery>, email: Collection<int, EmailDelivery>}
     */
    public function getRetryableDeliveries(): array
    {
        return [
            'sms' => SmsDelivery::where('status', 'failed')
                ->where('attempts', '<', 'max_attempts')
                ->orderBy('attempts', 'asc')
                ->get(),
            'email' => EmailDelivery::where('status', 'failed')
                ->where('attempts', '<', 'max_attempts')
                ->orderBy('attempts', 'asc')
                ->get(),
        ];
    }

    /**
     * Retry failed deliveries across all channels.
     *
     * @param  string|null  $channel  Specific channel to retry (null = all)
     * @return array{sms: int, email: int}
     */
    public function retryFailed(?string $channel = null): array
    {
        $results = ['sms' => 0, 'email' => 0];

        if ($channel === null || $channel === 'sms') {
            $smsService = app(SmsDeliveryService::class);
            $failedSms = $smsService->getFailedDeliveries();
            foreach ($failedSms as $delivery) {
                $smsService->sendWithRetry($delivery);
                $results['sms']++;
            }
        }

        if ($channel === null || $channel === 'email') {
            $emailService = app(EmailDeliveryService::class);
            $failedEmail = $emailService->getFailedDeliveries();
            foreach ($failedEmail as $delivery) {
                $emailService->sendWithRetry($delivery);
                $results['email']++;
            }
        }

        return $results;
    }
}
