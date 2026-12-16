<?php

declare(strict_types=1);

namespace App\Services\Email;

use App\Models\EmailDelivery;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Email Delivery Service
 *
 * Enhanced service for sending emails via SMTP with
 * delivery tracking, automatic retry, and reconciliation capabilities.
 */
class EmailDeliveryService
{
    /**
     * Send an email message to a subscriber with full tracking.
     *
     * @param  int|string|null  $subscriberId  The subscriber ID (optional)
     * @param  string  $email  Recipient email address
     * @param  string  $subject  Email subject
     * @param  string  $body  Email body content (HTML or text)
     * @param  string|null  $templateId  Optional template ID
     * @param  array  $metadata  Additional metadata (batch_id, etc.)
     * @return EmailDelivery The delivery record
     */
    public function send(
        int|string|null $subscriberId,
        string $email,
        string $subject,
        string $body,
        ?string $templateId = null,
        array $metadata = []
    ): EmailDelivery {
        // Create delivery record with all metadata
        $delivery = EmailDelivery::queue(
            $email,
            $subject,
            $body,
            $metadata['batch_id'] ?? null
        );

        // Associate with subscriber
        if ($subscriberId) {
            $delivery->subscriber_id = (string) $subscriberId;
            $delivery->save();
        }

        // Store template ID if provided
        if ($templateId) {
            $delivery->template_id = $templateId;
            $delivery->save();
        }

        // Attempt to send immediately
        $sendResult = $this->sendViaSmtp($email, $subject, $body, $delivery->email_delivery_id);

        if ($sendResult['success'] ?? true) {
            if (! empty($sendResult['message_id'] ?? false)) {
                $delivery->update(['gateway_message_id' => $sendResult['message_id']]);
            }
            $delivery->markAsSent();
        } else {
            $delivery->markAsFailed($sendResult['error'] ?? 'Unknown sending error');
            Log::error('Email send failed', [
                'email' => $email,
                'error' => $sendResult['error'] ?? null,
                'email_delivery_id' => $delivery->email_delivery_id,
            ]);
        }

        return $delivery;
    }

    /**
     * Send email via SMTP.
     *
     * @return array{success: bool, message_id?: string, error?: string}
     */
    protected function sendViaSmtp(string $email, string $subject, string $body, string $deliveryId): array
    {
        try {
            Mail::send([], [], function ($message) use ($email, $subject, $body, $deliveryId): void {
                $message->to($email)
                    ->subject($subject)
                    ->setBody($body, 'text/html')
                    ->getHeaders()->addTextHeader('X-Email-Delivery-ID', $deliveryId);
            });

            return [
                'success' => true,
                'message_id' => 'email_'.substr($deliveryId, 4), // Remove 'eml_' prefix
            ];
        } catch (\Throwable $e) {
            Log::error('SMTP send failed', [
                'email' => $email,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Send email to multiple recipients (bulk).
     *
     * @param  array<int, array{subscriber_id: int|string, email: string, subject: string, body: string}>  $recipients
     * @return array{delivered: int, failed: int, deliveries: Collection<EmailDelivery>}
     */
    public function sendBulk(array $recipients): array
    {
        $deliveries = new Collection;
        $delivered = 0;
        $failed = 0;

        foreach ($recipients as $recipient) {
            $delivery = $this->send(
                $recipient['subscriber_id'],
                $recipient['email'],
                $recipient['subject'],
                $recipient['body'],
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
            'deliveries' => $deliveries,
        ];
    }

    /**
     * Send email with retry logic.
     *
     * @param  EmailDelivery  $delivery  The delivery record
     * @return EmailDelivery The updated delivery record
     */
    public function sendWithRetry(EmailDelivery $delivery): EmailDelivery
    {
        $maxAttempts = config('email.retry.max_attempts', 3);

        if ($delivery->attempts >= $maxAttempts) {
            Log::error('Email max attempts reached', [
                'email_delivery_id' => $delivery->email_delivery_id,
                'attempts' => $delivery->attempts,
            ]);

            return $delivery;
        }

        $sendResult = $this->sendViaSmtp(
            $delivery->email,
            $delivery->subject,
            $delivery->body,
            $delivery->email_delivery_id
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
                Log::info("Email retry scheduled in {$retryWait}s", [
                    'email_delivery_id' => $delivery->email_delivery_id,
                    'next_attempt' => now()->addSeconds($retryWait)->toDateTimeString(),
                ]);
            }
        }

        return $delivery;
    }

    /**
     * Reconcile email deliveries with SMTP server reports.
     *
     * @param  array<int, array{message_id: string, status: string, error?: string}>  $smtpReports
     * @return int Number of deliveries reconciled
     */
    public function reconcile(array $smtpReports): int
    {
        $reconciled = 0;

        foreach ($smtpReports as $report) {
            $delivery = EmailDelivery::where('gateway_message_id', $report['message_id'] ?? null)
                ->first();

            if ($delivery) {
                $newStatus = $report['status'];

                match ($newStatus) {
                    'delivered', 'sent' => $delivery->markAsDelivered(),
                    'failed', 'bounced', 'rejected' => $delivery->markAsFailed($report['error'] ?? 'SMTP reported failure'),
                    default => null,
                };

                $reconciled++;
            }
        }

        return $reconciled;
    }

    /**
     * Process a batch of SMTP reports with error handling.
     *
     * @param  array  $smtpReports  Raw reports from SMTP server
     * @return array{reconciled: int, failed: int} Reconciliation results
     */
    public function processBatch(array $smtpReports): array
    {
        $reconciled = 0;
        $failed = 0;

        foreach ($smtpReports as $report) {
            try {
                $count = $this->reconcile([$report]);
                $reconciled += $count;
            } catch (\Throwable $e) {
                Log::error('Email reconciliation failed for report', [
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
     * Get delivery status for a subscriber's emails.
     *
     * @param  int|string  $subscriberId  The subscriber ID
     * @return Collection<EmailDelivery>
     */
    public function getSubscriberDeliveries(int|string $subscriberId): Collection
    {
        return EmailDelivery::where('subscriber_id', $subscriberId)
            ->orderByDesc('sent_at')
            ->get();
    }

    /**
     * Get failed deliveries that need retry.
     *
     * @return Collection<EmailDelivery>
     */
    public function getFailedDeliveries(): Collection
    {
        $maxAttempts = config('email.retry.max_attempts', 3);

        return EmailDelivery::where('status', 'failed')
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
        $query = EmailDelivery::query();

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
