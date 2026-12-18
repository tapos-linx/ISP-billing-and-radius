<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SelfCarePasswordRequest;
use App\Http\Requests\Api\V1\SelfCarePaymentMethodRequest;
use App\Http\Requests\Api\V1\SelfCarePlanChangeRequest;
use App\Http\Requests\Api\V1\SelfCareTicketRequest;
use App\Models\Ticket;
use App\Services\SelfCare\SelfCarePortalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * Self-Care Portal Controller
 *
 * Provides self-service capabilities for authenticated subscribers.
 */
class SelfCarePortalController extends Controller
{
    protected SelfCarePortalService $selfCareService;

    public function __construct(SelfCarePortalService $selfCareService)
    {
        $this->selfCareService = $selfCareService;
    }

    /**
     * Get subscriber profile.
     */
    public function profile(): JsonResponse
    {
        $subscriberId = Auth::user()?->subscriber_id;

        if (! $subscriberId) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'No subscriber linked to this account',
            ], 404);
        }

        $profile = $this->selfCareService->getProfile($subscriberId);

        if (! $profile) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'Subscriber not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $profile,
            'error' => null,
        ], 200);
    }

    /**
     * Change password.
     */
    public function changePassword(SelfCarePasswordRequest $request): JsonResponse
    {
        $subscriberId = Auth::user()?->subscriber_id;
        $validated = $request->validated();

        $result = $this->selfCareService->changePassword(
            $subscriberId,
            $validated['current_password'],
            $validated['new_password']
        );

        return response()->json($result, $result['success'] ? 200 : 400);
    }

    /**
     * Request password reset.
     */
    public function requestPasswordReset(): JsonResponse
    {
        $subscriberId = Auth::user()?->subscriber_id;

        $result = $this->selfCareService->requestPasswordReset($subscriberId);

        return response()->json($result, $result['success'] ? 200 : 400);
    }

    /**
     * Get available plans for upgrade/downgrade.
     */
    public function availablePlans(): JsonResponse
    {
        $subscriberId = Auth::user()?->subscriber_id;

        $plans = $this->selfCareService->getAvailablePlans($subscriberId);

        return response()->json([
            'success' => true,
            'data' => $plans,
            'error' => null,
        ], 200);
    }

    /**
     * Calculate pro-rata for plan change.
     */
    public function calculatePlanChange(SelfCarePlanChangeRequest $request): JsonResponse
    {
        $subscriberId = Auth::user()?->subscriber_id;
        $validated = $request->validated();

        $result = $this->selfCareService->calculatePlanChange(
            $subscriberId,
            $validated['new_tariff_id']
        );

        return response()->json($result, $result['success'] ? 200 : 400);
    }

    /**
     * Apply plan change.
     */
    public function applyPlanChange(SelfCarePlanChangeRequest $request): JsonResponse
    {
        $subscriberId = Auth::user()?->subscriber_id;
        $validated = $request->validated();

        $result = $this->selfCareService->applyPlanChange(
            $subscriberId,
            $validated['new_tariff_id'],
            $validated['immediate'] ?? false
        );

        return response()->json($result, $result['success'] ? 200 : 400);
    }

    /**
     * Get payment methods.
     */
    public function paymentMethods(): JsonResponse
    {
        $subscriberId = Auth::user()?->subscriber_id;

        $methods = $this->selfCareService->getPaymentMethods($subscriberId);

        return response()->json([
            'success' => true,
            'data' => $methods,
            'error' => null,
        ], 200);
    }

    /**
     * Add payment method.
     */
    public function addPaymentMethod(SelfCarePaymentMethodRequest $request): JsonResponse
    {
        $subscriberId = Auth::user()?->subscriber_id;
        $validated = $request->validated();

        $result = $this->selfCareService->addPaymentMethod($subscriberId, $validated);

        return response()->json($result, $result['success'] ? 201 : 400);
    }

    /**
     * Remove payment method.
     */
    public function removePaymentMethod(string $methodId): JsonResponse
    {
        $subscriberId = Auth::user()?->subscriber_id;

        $result = $this->selfCareService->removePaymentMethod($subscriberId, $methodId);

        return response()->json($result, $result['success'] ? 200 : 400);
    }

    /**
     * Create support ticket.
     */
    public function createTicket(SelfCareTicketRequest $request): JsonResponse
    {
        $subscriberId = Auth::user()?->subscriber_id;
        $validated = $request->validated();

        $result = $this->selfCareService->createTicket($subscriberId, $validated);

        return response()->json($result, $result['success'] ? 201 : 400);
    }

    /**
     * List tickets.
     */
    public function tickets(): JsonResponse
    {
        $subscriberId = Auth::user()?->subscriber_id;
        $status = request('status');

        $tickets = $this->selfCareService->getTickets($subscriberId, $status);

        return response()->json([
            'success' => true,
            'data' => $tickets->map(function (Ticket $ticket) {
                return [
                    'ticket_id' => $ticket->ticket_id,
                    'subject' => $ticket->subject,
                    'description' => $ticket->description,
                    'category' => $ticket->category,
                    'priority' => $ticket->priority,
                    'status' => $ticket->status,
                    'created_at' => $ticket->created_at?->toISOString(),
                    'updated_at' => $ticket->updated_at?->toISOString(),
                ];
            }),
            'error' => null,
        ], 200);
    }

    /**
     * Add comment to ticket.
     */
    public function addTicketComment(string $ticketId, SelfCareTicketRequest $request): JsonResponse
    {
        $subscriberId = Auth::user()?->subscriber_id;
        $validated = $request->validated();

        $result = $this->selfCareService->addTicketComment(
            $subscriberId,
            $ticketId,
            $validated['comment'] ?? $validated['description'] ?? ''
        );

        return response()->json($result, $result['success'] ? 200 : 400);
    }

    /**
     * Get usage history.
     */
    public function usageHistory(): JsonResponse
    {
        $subscriberId = Auth::user()?->subscriber_id;
        $months = (int) request('months', 6);

        $history = $this->selfCareService->getUsageHistory($subscriberId, $months);

        return response()->json([
            'success' => true,
            'data' => $history,
            'error' => null,
        ], 200);
    }

    /**
     * Get invoices.
     */
    public function invoices(): JsonResponse
    {
        $subscriberId = Auth::user()?->subscriber_id;
        $limit = (int) request('limit', 12);

        $invoices = $this->selfCareService->getInvoices($subscriberId, $limit);

        return response()->json([
            'success' => true,
            'data' => $invoices,
            'error' => null,
        ], 200);
    }
}
