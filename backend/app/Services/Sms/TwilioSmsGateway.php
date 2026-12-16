<?php

declare(strict_types=1);

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Twilio SMS Gateway Driver
 *
 * Sends SMS messages via Twilio's REST API.
 */
class TwilioSmsGateway implements SmsGatewayInterface
{
    public function __construct(
        protected ?string $accountSid = null,
        protected ?string $authToken = null,
        protected ?string $fromNumber = null
    ) {
        $this->accountSid = $accountSid ?? config('services.twilio.account_sid');
        $this->authToken = $authToken ?? config('services.twilio.auth_token');
        $this->fromNumber = $fromNumber ?? config('services.twilio.from_number');
    }

    /**
     * Send an SMS message via Twilio.
     *
     * @param  string  $phoneNumber  Recipient phone number
     * @param  string  $message  SMS content
     * @param  string|null  $reference  Optional reference ID for tracking
     * @return array{success: bool, message_id?: string, error?: string}
     */
    public function send(string $phoneNumber, string $message, ?string $reference = null): array
    {
        // Normalize phone number to E.164 format
        $normalizedPhone = $this->normalizeE164($phoneNumber);

        $url = "https://api.twilio.com/2010-04-01/Accounts/{$this->accountSid}/Messages.json";

        try {
            $response = Http::withBasicAuth((string) $this->accountSid, (string) $this->authToken)
                ->timeout(10)
                ->asForm()
                ->post($url, [
                    'From' => $this->fromNumber,
                    'To' => $normalizedPhone,
                    'Body' => $message,
                ]);

            if ($response->successful()) {
                $data = $response->json();

                return [
                    'success' => true,
                    'message_id' => $data['sid'] ?? 'TW-'.strtoupper(Str::random(12)),
                    'recipient' => $normalizedPhone,
                    'status' => $data['status'] ?? 'queued',
                ];
            }

            $error = $response->json()['message'] ?? $response->body() ?? '';

            Log::error('Twilio SMS send failed', [
                'phone' => $normalizedPhone,
                'error' => $error,
                'status' => $response->status(),
            ]);

            return [
                'success' => false,
                'message_id' => null,
                'error' => $error,
            ];
        } catch (Throwable $e) {
            Log::error('Twilio SMS exception', [
                'phone' => $normalizedPhone,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message_id' => null,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Check delivery status of a sent message.
     *
     * @param  string  $messageId  The Twilio message SID
     * @return array{status: string, delivered?: bool, error?: string}
     */
    public function status(string $messageId): array
    {
        $url = "https://api.twilio.com/2010-04-01/Accounts/{$this->accountSid}/Messages/{$messageId}.json";

        try {
            $response = Http::withBasicAuth((string) $this->accountSid, (string) $this->authToken)
                ->timeout(10)
                ->get($url);

            if ($response->successful()) {
                $data = $response->json();
                $status = $data['status'] ?? 'unknown';

                return [
                    'status' => $status,
                    'delivered' => $status === 'delivered',
                ];
            }

            return [
                'status' => 'error',
                'delivered' => false,
                'error' => $response->json()['message'] ?? $response->body(),
            ];
        } catch (Throwable $e) {
            return [
                'status' => 'error',
                'delivered' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Get the gateway name identifier.
     */
    public function name(): string
    {
        return 'twilio';
    }

    /**
     * Normalize phone number to E.164 format.
     */
    protected function normalizeE164(string $phoneNumber): string
    {
        $clean = preg_replace('/[^0-9+]/', '', $phoneNumber) ?? '';

        // If already in E.164 format
        if (str_starts_with($clean, '+')) {
            return $clean;
        }

        // Bangladesh numbers: 01XXXXXXXXX -> +8801XXXXXXXXX
        if (str_starts_with($clean, '01')) {
            return '+88'.$clean;
        }

        // If starts with 880, add +
        if (str_starts_with($clean, '880')) {
            return '+'.$clean;
        }

        // Default: assume it needs country code
        return '+'.$clean;
    }
}
