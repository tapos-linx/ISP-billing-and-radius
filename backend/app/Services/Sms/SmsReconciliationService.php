<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Models\SmsDelivery;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;

/**
 * SMS Reconciliation Service
 *
 * Processes delivery status reports from SMS carriers/gateways
 * and reconciles them with local delivery records.
 */
class SmsReconciliationService
{
    public function __construct(
        protected SmsDeliveryService $deliveryService
    ) {}

    /**
     * Process delivery reports from a carrier webhook.
     *
     * @param  string  $gateway  The gateway name (twilio, ssl_wireless, etc.)
     * @param  array  $payload  Raw webhook payload from carrier
     * @return array{processed: int, failed: int, errors: array<int, string>}
     */
    public function processCarrierWebhook(string $gateway, array $payload): array
    {
        $processed = 0;
        $failed = 0;
        $errors = [];

        $reports = $this->normalizeReports($gateway, $payload);

        foreach ($reports as $report) {
            try {
                $delivery = SmsDelivery::where('gateway_message_id', $report['message_id'])
                    ->where('gateway', $gateway)
                    ->first();

                if ($delivery) {
                    $this->updateDeliveryStatus($delivery, $report);
                    $processed++;
                } else {
                    // Delivery record not found - log for investigation
                    Log::warning('SMS reconciliation: delivery record not found', [
                        'gateway' => $gateway,
                        'message_id' => $report['message_id'],
                        'status' => $report['status'],
                    ]);
                    $failed++;
                }
            } catch (\Throwable $e) {
                Log::error('SMS reconciliation error', [
                    'gateway' => $gateway,
                    'report' => $report,
                    'error' => $e->getMessage(),
                ]);
                $errors[] = $e->getMessage();
                $failed++;
            }
        }

        return ['processed' => $processed, 'failed' => $failed, 'errors' => $errors];
    }

    /**
     * Normalize carrier-specific webhook payloads to a common format.
     *
     * @param  string  $gateway
     * @param  array  $payload
     * @return array<int, array{message_id: string, status: string, error?: string}>
     */
    protected function normalizeReports(string $gateway, array $payload): array
    {
        return match ($gateway) {
            'twilio' => $this->normalizeTwilio($payload),
            'ssl_wireless' => $this->normalizeSslWireless($payload),
            'http' => $this->normalizeGenericHttp($payload),
            default => $this->normalizeGeneric($payload),
        };
    }

    /**
     * Normalize Twilio webhook payload.
     */
    protected function normalizeTwilio(array $payload): array
    {
        // Twilio sends individual webhooks per message
        if (isset($payload['MessageSid'])) {
            return [[
                'message_id' => $payload['MessageSid'],
                'status' => $this->mapTwilioStatus($payload['MessageStatus'] ?? 'unknown'),
                'error' => $payload['ErrorMessage'] ?? null,
            ]];
        }

        // Batch status callback
        if (isset($payload['Messages'])) {
            return array_map(fn ($msg) => [
                'message_id' => $msg['MessageSid'],
                'status' => $this->mapTwilioStatus($msg['MessageStatus'] ?? 'unknown'),
                'error' => $msg['ErrorMessage'] ?? null,
            ], $payload['Messages']);
        }

        return [];
    }

    /**
     * Map Twilio status to internal status.
     */
    protected function mapTwilioStatus(string $twilioStatus): string
    {
        return match ($twilioStatus) {
            'queued', 'sending', 'sent' => 'sent',
            'delivered' => 'delivered',
            'failed', 'undelivered' => 'failed',
            default => 'unknown',
        };
    }

    /**
     * Normalize SSL Wireless webhook payload.
     */
    protected function normalizeSslWireless(array $payload): array
    {
        // SSL Wireless sends delivery reports in a specific format
        if (isset($payload['delivery_report'])) {
            $reports = $payload['delivery_report'];
            if (! is_array($reports)) {
                $reports = [$reports];
            }

            return array_map(fn ($r) => [
                'message_id' => $r['smsid'] ?? $r['csms_id'] ?? '',
                'status' => $this->mapSslWirelessStatus($r['status'] ?? 'unknown'),
                'error' => $r['error'] ?? null,
            ], $reports);
        }

        return [];
    }

    /**
     * Map SSL Wireless status to internal status.
     */
    protected function mapSslWirelessStatus(string $status): string
    {
        return match (strtolower($status)) {
            'delivered', 'dlvrd' => 'delivered',
            'sent', 'submitted' => 'sent',
            'failed', 'expired', 'rejected', 'undelivered' => 'failed',
            default => 'unknown',
        };
    }

    /**
     * Normalize Generic HTTP gateway webhook payload.
     */
    protected function normalizeGenericHttp(array $payload): array
    {
        // Expects a standard format
        if (isset($payload['message_id'], $payload['status'])) {
            return [[
                'message_id' => $payload['message_id'],
                'status' => $payload['status'],
                'error' => $payload['error'] ?? null,
            ]];
        }

        return [];
    }

    /**
     * Normalize generic payload (fallback).
     */
    protected function normalizeGeneric(array $payload): array
    {
        // Try common keys
        $messageId = $payload['message_id']
            ?? $payload['msg_id']
            ?? $payload['smsid']
            ?? $payload['id']
            ?? '';

        $status = $payload['status']
            ?? $payload['delivery_status']
            ?? 'unknown';

        if ($messageId) {
            return [[
                'message_id' => $messageId,
                'status' => $status,
                'error' => $payload['error'] ?? $payload['error_message'] ?? null,
            ]];
        }

        return [];
    }

    /**
     * Update delivery record status based on carrier report.
     */
    protected function updateDeliveryStatus(SmsDelivery $delivery, array $report): void
    {
        $status = $report['status'];
        $error = $report['error'] ?? null;

        match ($status) {
            'delivered' => $delivery->markAsDelivered(),
            'sent' => $delivery->markAsSent(),
            'failed' => $delivery->markAsFailed($error ?? 'Carrier reported failure'),
            default => null,
        };

        Log::info('SMS delivery status updated via reconciliation', [
            'sms_delivery_id' => $delivery->sms_delivery_id,
            'gateway' => $delivery->gateway,
            'old_status' => $delivery->getOriginal('status'),
            'new_status' => $status,
            'message_id' => $report['message_id'],
        ]);
    }

    /**
     * Manually trigger reconciliation for failed deliveries.
     *
     * Queries carrier APIs for status of failed/pending messages.
     *
     * @param  int  $hoursBack  How many hours back to check
     * @return array{checked: int, updated: int}
     */
    public function reconcileFailedDeliveries(int $hoursBack = 24): array
    {
        $checked = 0;
        $updated = 0;

        $deliveries = SmsDelivery::whereIn('status', ['failed', 'sent', 'queued'])
            ->where('created_at', '>=', now()->subHours($hoursBack))
            ->whereNotNull('gateway_message_id')
            ->get();

        foreach ($deliveries as $delivery) {
            try {
                $status = $this->deliveryService->getGateway()->status($delivery->gateway_message_id);

                if ($status['delivered'] ?? false) {
                    $delivery->markAsDelivered();
                    $updated++;
                } elseif (isset($status['status']) && $status['status'] === 'failed') {
                    $delivery->markAsFailed($status['error'] ?? 'Carrier reported failure');
                    $updated++;
                }

                $checked++;
            } catch (\Throwable $e) {
                Log::error('SMS reconciliation check failed', [
                    'sms_delivery_id' => $delivery->sms_delivery_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return ['checked' => $checked, 'updated' => $updated];
    }
}