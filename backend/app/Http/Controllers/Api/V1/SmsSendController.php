<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SmsSendRequest;
use App\Models\SmsDelivery;
use App\Services\Sms\SmsDeliveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 2: SMS Send Controller
 *
 * Handles SMS message sending with delivery tracking and retry logic.
 *
 * @version 1.0
 */
class SmsSendController extends Controller
{
    protected SmsDeliveryService $smsService;

    public function __construct(SmsDeliveryService $smsService)
    {
        $this->smsService = $smsService;
    }

    /**
     * Send an SMS message.
     *
     * @param  SmsSendRequest  $request  The validated request
     */
    public function send(SmsSendRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $subscriberId = $validated['subscriber_id'] ?? null;

        $delivery = $this->smsService->send(
            $subscriberId,
            $validated['phone_number'],
            $validated['message'],
            $validated['template_id'] ?? null
        );

        return response()->json([
            'success' => true,
            'data' => [
                'sms_delivery_id' => $delivery->sms_delivery_id,
                'status' => $delivery->status,
                'gateway' => $delivery->gateway,
                'phone_number' => $delivery->phone_number,
                'sent_at' => $delivery->sent_at?->toISOString(),
                'max_attempts' => $delivery->max_attempts,
                'attempts' => $delivery->attempts,
            ],
            'error' => null,
        ], 202);
    }

    /**
     * Check SMS delivery status.
     *
     * @param  string  $smsDeliveryId  The SMS delivery ID
     */
    public function status(string $smsDeliveryId): JsonResponse
    {
        $delivery = SmsDelivery::where('sms_delivery_id', $smsDeliveryId)->first();

        if (! $delivery) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'SMS delivery record not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'sms_delivery_id' => $delivery->sms_delivery_id,
                'status' => $delivery->status,
                'gateway' => $delivery->gateway,
                'phone_number' => $delivery->phone_number,
                'attempts' => $delivery->attempts,
                'max_attempts' => $delivery->max_attempts,
                'sent_at' => $delivery->sent_at?->toISOString(),
                'delivered_at' => $delivery->delivered_at?->toISOString(),
                'error_message' => $delivery->error_message,
                'gateway_message_id' => $delivery->gateway_message_id,
            ],
            'error' => null,
        ], 200);
    }

    /**
     * Retry failed SMS delivery.
     *
     * @param  string  $smsDeliveryId  The SMS delivery ID
     */
    public function retry(string $smsDeliveryId): JsonResponse
    {
        $delivery = SmsDelivery::where('sms_delivery_id', $smsDeliveryId)->first();

        if (! $delivery) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'SMS delivery record not found',
            ], 404);
        }

        if ($delivery->status !== 'failed') {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'Only failed deliveries can be retried',
            ], 400);
        }

        if ($delivery->isMaxAttemptsReached()) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'Maximum retry attempts reached',
            ], 400);
        }

        $this->smsService->sendWithRetry($delivery);

        return response()->json([
            'success' => true,
            'data' => [
                'sms_delivery_id' => $delivery->sms_delivery_id,
                'status' => $delivery->status,
                'attempts' => $delivery->attempts,
                'max_attempts' => $delivery->max_attempts,
            ],
            'error' => null,
        ], 202);
    }

    /**
     * Get failed deliveries needing retry.
     */
    public function failed(): JsonResponse
    {
        $deliveries = SmsDelivery::where('status', 'failed')
            ->where('attempts', '<', 'max_attempts')
            ->orderBy('attempts', 'asc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $deliveries->map(fn ($d) => [
                'sms_delivery_id' => $d->sms_delivery_id,
                'phone_number' => $d->phone_number,
                'attempts' => $d->attempts,
                'max_attempts' => $d->max_attempts,
                'error_message' => $d->error_message,
                'created_at' => $d->created_at?->toISOString(),
            ])->toArray(),
            'error' => null,
        ], 200);
    }
}
