<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Sms\SmsDeliveryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Phase 2 Task 3: Async, tenant-scoped, idempotent SMS confirmation hook for cash collections.
 *
 * - Never executed synchronously inside the DB transaction.
 * - Scoped by tenant_id and collection_id.
 * - Uses ShouldBeUnique + an atomic cache idempotency marker to prevent duplicate SMS sends.
 * - Never logs raw SMS gateway API keys or credentials.
 */
class SendCashCollectionSmsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $backoff = 10;

    public int $uniqueFor = 86400;

    public readonly string $idempotencyKey;

    public function __construct(
        public readonly int $tenantId,
        public readonly string $collectionId,
        public readonly string $receiptNumber,
        public readonly string $amountBdt,
        public readonly string $recipientMobile,
        public readonly ?string $subscriberId = null,
        ?string $idempotencyKey = null,
    ) {
        $this->idempotencyKey = $idempotencyKey !== null && trim($idempotencyKey) !== ''
            ? trim($idempotencyKey)
            : "cash-collection-sms:{$this->tenantId}:{$this->collectionId}";
    }

    public function uniqueId(): string
    {
        return $this->idempotencyKey;
    }

    public function handle(SmsDeliveryService $smsService): void
    {
        $sentMarkerKey = "sms:sent:{$this->idempotencyKey}";
        $claimKey = "sms:claim:{$this->idempotencyKey}";

        // Already successfully sent for this tenant/collection idempotency key.
        if (Cache::has($sentMarkerKey)) {
            Log::info('SendCashCollectionSmsJob skipped duplicate (already sent)', [
                'tenant_id' => $this->tenantId,
                'collection_id' => $this->collectionId,
                'receipt_number' => $this->receiptNumber,
                'idempotency_key' => $this->idempotencyKey,
            ]);

            return;
        }

        // Prevent concurrent duplicate execution by two workers.
        if (! Cache::add($claimKey, 1, now()->addMinutes(5))) {
            Log::info('SendCashCollectionSmsJob skipped duplicate (in progress)', [
                'tenant_id' => $this->tenantId,
                'collection_id' => $this->collectionId,
                'receipt_number' => $this->receiptNumber,
                'idempotency_key' => $this->idempotencyKey,
            ]);

            return;
        }

        $message = sprintf(
            'Payment received: BDT %s. Receipt: %s. Thank you.',
            $this->amountBdt,
            $this->receiptNumber,
        );

        try {
            $delivery = $smsService->send(
                subscriberId: $this->subscriberId,
                phoneNumber: $this->recipientMobile,
                message: $message,
                templateId: 'cash_collection_confirmation',
                metadata: [
                    'tenant_id' => $this->tenantId,
                    'collection_id' => $this->collectionId,
                    'idempotency_key' => $this->idempotencyKey,
                ],
            );
        } catch (\Throwable $e) {
            Cache::forget($claimKey);
            throw $e;
        }

        if ($delivery->status === 'failed') {
            Cache::forget($claimKey);

            Log::warning('SendCashCollectionSmsJob delivery failed', [
                'tenant_id' => $this->tenantId,
                'collection_id' => $this->collectionId,
                'receipt_number' => $this->receiptNumber,
                'mobile_masked' => $this->maskMobile($this->recipientMobile),
                'sms_delivery_id' => $delivery->sms_delivery_id,
            ]);

            throw new RuntimeException(sprintf(
                'Cash collection SMS delivery failed for collection %s (tenant %d).',
                $this->collectionId,
                $this->tenantId,
            ));
        }

        Cache::put($sentMarkerKey, $delivery->sms_delivery_id ?? 'sent', now()->addDays(7));
        Cache::forget($claimKey);

        Log::info('SendCashCollectionSmsJob delivered', [
            'tenant_id' => $this->tenantId,
            'collection_id' => $this->collectionId,
            'receipt_number' => $this->receiptNumber,
            'mobile_masked' => $this->maskMobile($this->recipientMobile),
            'sms_delivery_id' => $delivery->sms_delivery_id,
            'status' => $delivery->status,
        ]);
    }

    private function maskMobile(string $mobile): string
    {
        $digits = preg_replace('/\D+/', '', $mobile) ?? '';
        $len = strlen($digits);

        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        return str_repeat('*', max(0, $len - 4)).substr($digits, -4);
    }
}
