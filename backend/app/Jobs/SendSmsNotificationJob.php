<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Sms\SmsDeliveryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * P0-3: Queueable SMS Notification Worker Job
 */
class SendSmsNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(
        public string $mobile,
        public string $message,
        public ?string $templateId = null
    ) {}

    public function handle(SmsDeliveryService $smsService): void
    {
        $delivery = $smsService->send(
            null, // No subscriber ID for generic notifications
            $this->mobile,
            $this->message,
            $this->templateId
        );

        if ($delivery->status === 'failed') {
            Log::warning('SendSmsNotificationJob delivery failed', [
                'mobile' => $this->mobile,
                'error' => $delivery->error_message,
            ]);

            throw new \RuntimeException(sprintf('SMS delivery failed to %s: %s', $this->mobile, $delivery->error_message ?? 'Unknown error'));
        }

        Log::info('SendSmsNotificationJob delivered successfully', [
            'mobile' => $this->mobile,
            'sms_delivery_id' => $delivery->sms_delivery_id,
            'gateway_message_id' => $delivery->gateway_message_id,
        ]);
    }
}
