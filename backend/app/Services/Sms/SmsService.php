<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Models\SmsDelivery;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Phase 2: SMS Service
 *
 * Handles sending SMS messages via multiple gateways with delivery tracking,
 * automatic retry, and reconciliation.
 *
 * @version 2.0
 */
class SmsService
{
    protected SmsGatewayInterface $gateway;

    public function __construct()
    {
        $this->gateway = $this->resolveGateway();
    }

    /**
     * Resolve the appropriate SMS gateway based on configuration.
     */
    protected function resolveGateway(): SmsGatewayInterface
    {
        $gateway = config('sms.default_gateway', 'mock');

        switch ($gateway) {
            case 'twilio':
                return new TwilioSmsGateway;
            case 'http':
                return new GenericHttpSmsDriver;
            case 'mock':
            default:
                return new MockSmsDriver;
        }
    }

    /**
     * Send an SMS message to a subscriber.
     *
     * @param  int|string  $subscriberId  The subscriber ID
     * @param  string  $phoneNumber  Recipient phone number
     * @param  string  $message  SMS content
     * @param  string|null  $templateId  Optional template ID
     * @return SmsDelivery The delivery record
     */
    public function sendToSubscriber(int|string $subscriberId, string $phoneNumber, string $message, ?string $templateId = null): SmsDelivery
    {
        // Create delivery record
        $delivery = SmsDelivery::queue(
            $this->gateway->name(),
            $phoneNumber,
            $message
        );

        // Associate with subscriber if provided
        if ($subscriberId) {
            $delivery->subscriber()->associate($subscriberId);
            $delivery->save();
        }

        // Attempt to send
        $sendResult = $this->gateway->send($phoneNumber, $message, $delivery->sms_delivery_id);

        if ($sendResult['success'] ?? true) {
            // Update with gateway message ID if provided
            if (! empty($sendResult['message_id'] ?? false)) {
                $delivery->update(['gateway_message_id' => $sendResult['message_id']]);
            }
            $delivery->markAsSent();
        } else {
            // Handle send failure
            $delivery->markAsFailed($sendResult['error'] ?? 'Unknown sending error');
            Log::error('SMS send failed', [
                'gateway' => $this->gateway->name(),
                'phone_number' => $phoneNumber,
                'error' => $sendResult['error'] ?? null,
            ]);
        }

        return $delivery;
    }

    /**
     * Send SMS with retry logic.
     *
     * @param  SmsDelivery  $delivery  The delivery record
     * @return SmsDelivery The updated delivery record
     */
    public function sendWithRetry(SmsDelivery $delivery): SmsDelivery
    {
        if ($delivery->isMaxAttemptsReached()) {
            Log::error('SMS max attempts reached', [
                'sms_delivery_id' => $delivery->sms_delivery_id,
                'attempts' => $delivery->attempts,
                'gateway' => $delivery->gateway,
            ]);

            return $delivery;
        }

        $phoneNumber = $delivery->phone_number;
        $message = $delivery->message;

        $sendResult = $this->gateway->send($phoneNumber, $message, $delivery->sms_delivery_id);

        if ($sendResult['success'] ?? true) {
            if (! empty($sendResult['message_id'] ?? false)) {
                $delivery->update(['gateway_message_id' => $sendResult['message_id']]);
            }
            $delivery->markAsSent();
        } else {
            $delivery->markAsFailed($sendResult['error'] ?? 'Unknown sending error');
            $delivery->refresh();

            // Schedule retry if not at max attempts
            if (! $delivery->isMaxAttemptsReached()) {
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
     * This method should be called periodically (e.g., via cron) to process
     * delivery status reports from SMS carriers/gateways.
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
                }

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
        return SmsDelivery::where('status', 'failed')
            ->where('attempts', '<', 'max_attempts')
            ->get();
    }
}
