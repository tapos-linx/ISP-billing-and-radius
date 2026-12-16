<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Models\SmsDelivery;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Log;

/**
 * SMS Delivery Service
 *
 * Enhanced service for sending SMS messages via multiple gateways with
 * delivery tracking, automatic retry, and reconciliation capabilities.
 */
class SmsDeliveryService
{
    protected SmsGatewayInterface $gateway;

    public function __construct(?SmsGatewayInterface $gateway = null)
    {
        $this->gateway = $gateway ?? $this->resolveGateway();
    }

    /**
     * Resolve the appropriate SMS gateway based on configuration.
     */
    protected function resolveGateway(): SmsGatewayInterface
    {
        $gatewayName = config('sms.default_gateway', 'mock');
        $gateways = config('sms.gateways', []);

        if (! isset($gateways[$gatewayName])) {
            Log::warning("SMS gateway '{$gatewayName}' not configured, falling back to mock");
            $gatewayName = 'mock';
        }

        $config = $gateways[$gatewayName];
        $driverClass = $config['driver'] ?? MockSmsDriver::class;

        // Remove the driver key before passing to constructor
        unset($config['driver']);

        /** @var SmsGatewayInterface $gateway */
        $gateway = new $driverClass(...array_values($config));

        return $gateway;
    }

    /**
     * Send an SMS message to a subscriber with full tracking.
     *
     * @param  int|string|null  $subscriberId  The subscriber ID (optional)
     * @param  string  $phoneNumber  Recipient phone number
     * @param  string  $message  SMS content
     * @param  string|null  $templateId  Optional template ID
     * @param  array  $metadata  Additional metadata (batch_id, etc.)
     * @return SmsDelivery The delivery record
     */
    public function send(
        int|string|null $subscriberId,
        string $phoneNumber,
        string $message,
        ?string $templateId = null,
        array $metadata = []
    ): SmsDelivery {
        // Create delivery record with all metadata
        $delivery = SmsDelivery::queue(
            $this->gateway->name(),
            $phoneNumber,
            $message,
            $metadata['batch_id'] ?? null
        );

        // Associate with subscriber
        if ($subscriberId !== null) {
            $delivery->subscriber_id = (int) $subscriberId;
            $delivery->save();
        }

        // Store template ID if provided
        if ($templateId) {
            $delivery->template_id = $templateId;
            $delivery->save();
        }

        // Attempt to send immediately
        $sendResult = $this->gateway->send($phoneNumber, $message, $delivery->sms_delivery_id);

        if ($sendResult['success'] ?? true) {
            if (! empty($sendResult['message_id'] ?? false)) {
                $delivery->update(['gateway_message_id' => $sendResult['message_id']]);
            }
            $delivery->markAsSent();
        } else {
            $errorMessage = data_get($sendResult, 'error', 'Unknown sending error');
            $delivery->markAsFailed($errorMessage);
            Log::error('SMS send failed', [
                'gateway' => $this->gateway->name(),
                'phone_number' => $phoneNumber,
                'error' => $errorMessage,
                'sms_delivery_id' => $delivery->sms_delivery_id,
            ]);
        }

        return $delivery;
    }

    /**
     * Send SMS to multiple recipients (bulk).
     *
     * @param  array<int, array{subscriber_id: int|string, phone_number: string, message: string}>  $recipients
     * @return array{delivered: int, failed: int, deliveries: Collection<SmsDelivery>}
     */
    public function sendBulk(array $recipients): array
    {
        /** @var SupportCollection<int, SmsDelivery> $deliveries */
        $deliveries = collect();
        $delivered = 0;
        $failed = 0;

        foreach ($recipients as $recipient) {
            $delivery = $this->send(
                $recipient['subscriber_id'],
                $recipient['phone_number'],
                $recipient['message'],
                $recipient['template_id'] ?? null,
                $recipient['metadata'] ?? []
            );

            $deliveries->push($delivery);

            if ($delivery->status === 'sent') {
                $delivered++;
            } else {
                $failed++;
            }
        }

        return [
            'delivered' => $delivered,
            'failed' => $failed,
            'deliveries' => new Collection($deliveries->all()),
        ];
    }

    /**
     * Send SMS with retry logic.
     *
     * @param  SmsDelivery  $delivery  The delivery record
     * @return SmsDelivery The updated delivery record
     */
    public function sendWithRetry(SmsDelivery $delivery): SmsDelivery
    {
        $maxAttempts = config('sms.retry.max_attempts', 3);

        if ($delivery->attempts >= $maxAttempts) {
            Log::error('SMS max attempts reached', [
                'sms_delivery_id' => $delivery->sms_delivery_id,
                'attempts' => $delivery->attempts,
                'gateway' => $delivery->gateway,
            ]);

            return $delivery;
        }

        $sendResult = $this->gateway->send(
            $delivery->phone_number,
            $delivery->message,
            $delivery->sms_delivery_id
        );

        if ($sendResult['success'] ?? true) {
            if (! empty($sendResult['message_id'] ?? false)) {
                $delivery->update(['gateway_message_id' => $sendResult['message_id']]);
            }
            $delivery->markAsSent();
        } else {
            $delivery->markAsFailed($sendResult['error'] ?? 'Unknown sending error');

            // Schedule retry if not at max attempts
            if ($delivery->attempts < $maxAttempts) {
                $retryWait = $delivery->getRetryWaitSeconds();
                Log::info("SMS retry scheduled in {$retryWait}s", [
                    'sms_delivery_id' => $delivery->sms_delivery_id,
                    'next_attempt' => now()->addSeconds($retryWait)->toDateTimeString(),
                ]);
            }
        }

        return $delivery;
    }

    /**
     * Reconcile SMS deliveries with carrier reports.
     *
     * @param  array<int, array{message_id: string, status: string, error?: string}>  $carrierReports
     * @return int Number of deliveries reconciled
     */
    public function reconcile(array $carrierReports): int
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
     * Get delivery status for a subscriber's SMS messages.
     *
     * @param  int|string  $subscriberId  The subscriber ID
     * @return Collection<SmsDelivery>
     */
    public function getSubscriberDeliveries(int|string $subscriberId): Collection
    {
        return SmsDelivery::where('subscriber_id', $subscriberId)
            ->orderByDesc('sent_at')
            ->get();
    }

    /**
     * Get failed deliveries that need retry.
     *
     * @return Collection<SmsDelivery>
     */
    public function getFailedDeliveries(): Collection
    {
        $maxAttempts = config('sms.retry.max_attempts', 3);

        return SmsDelivery::where('status', 'failed')
            ->where('attempts', '<', $maxAttempts)
            ->get();
    }

    /**
     * Get delivery statistics for a time period.
     *
     * @return array{total: int, sent: int, delivered: int, failed: int, pending: int}
     */
    public function getStatistics(?Carbon $from = null, ?Carbon $to = null): array
    {
        $query = SmsDelivery::query();

        if ($from) {
            $query->where('created_at', '>=', $from);
        }

        if ($to) {
            $query->where('created_at', '<=', $to);
        }

        return [
            'total' => $query->count(),
            'sent' => (clone $query)->where('status', 'sent')->count(),
            'delivered' => (clone $query)->where('status', 'delivered')->count(),
            'failed' => (clone $query)->where('status', 'failed')->count(),
            'pending' => (clone $query)->where('status', 'queued')->count(),
        ];
    }
}
