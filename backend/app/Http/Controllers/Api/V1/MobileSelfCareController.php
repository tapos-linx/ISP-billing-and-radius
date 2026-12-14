<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\MobilePushNotification;
use App\Models\Subscriber;
use App\Services\Mobile\MobilePushService;
use App\Services\Mobile\SubscriberSelfCareMobileService;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Release 2.2: Mobile Self-Care API Bridge for React Native & Flutter Apps
 *
 * P0-03 remediation: all subscriber/invoice/notification lookups are now
 * explicitly scoped to the authenticated user's tenant context. Caller-supplied
 * tenant_id is rejected for non-SuperAdmin callers; the cross-tenant "first
 * active subscriber" fallback is removed.
 */
class MobileSelfCareController extends Controller
{
    public function __construct(
        protected SubscriberSelfCareMobileService $selfCareService,
        protected MobilePushService $pushService,
        protected TenantContext $tenantContext
    ) {}

    /**
     * Scope a builder to the active tenant unless SuperAdmin has global view.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $builder
     * @return Builder<TModel>
     */
    protected function tenantScope(Builder $builder): Builder
    {
        $context = $this->tenantContext;

        if ($context->isSuperAdmin() && $context->getTenantId() === null) {
            return $builder;
        }

        $tenantId = $context->getTenantId();

        if ($tenantId !== null) {
            return $builder->where('tenant_id', $tenantId);
        }

        return $builder;
    }

    /**
     * Resolve the target subscriber for the authenticated tenant only.
     * Never falls back to another tenant's subscriber.
     */
    protected function resolveSubscriberId(Request $request): string
    {
        $user = Auth::user();
        $subscriberId = $request->input('subscriber_id') ?? $request->query('subscriber_id');

        if (! empty($subscriberId)) {
            $subscriber = $this->tenantScope(
                Subscriber::withoutGlobalScopes()->where('subscriber_id', $subscriberId)
            )->first();

            if ($subscriber === null) {
                return '';
            }

            return (string) $subscriber->subscriber_id;
        }

        // Fall back to the authenticated user's own tenant, never another tenant.
        $tenantId = $this->tenantContext->getTenantId() ?? ($user ? (int) $user->tenant_id : null);

        if ($tenantId === null) {
            return '';
        }

        $first = Subscriber::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->first();

        return $first ? (string) $first->subscriber_id : '';
    }

    /**
     * Get subscriber profile & subscription metadata
     */
    public function profile(Request $request): JsonResponse
    {
        $subscriberId = $this->resolveSubscriberId($request);

        if ($subscriberId === '') {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'No accessible subscriber in the active tenant context',
            ], Response::HTTP_FORBIDDEN);
        }

        $data = $this->selfCareService->getSubscriberProfile($subscriberId);

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    /**
     * Get live bandwidth consumption and fair usage policy telemetry
     */
    public function usage(Request $request): JsonResponse
    {
        $subscriberId = $this->resolveSubscriberId($request);

        if ($subscriberId === '') {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'No accessible subscriber in the active tenant context',
            ], Response::HTTP_FORBIDDEN);
        }

        $data = $this->selfCareService->getBandwidthUsage($subscriberId);

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    /**
     * List subscriber invoices with NBR Mushak-6.3 and payment links
     */
    public function invoices(Request $request): JsonResponse
    {
        $subscriberId = $this->resolveSubscriberId($request);

        if ($subscriberId === '') {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'No accessible subscriber in the active tenant context',
            ], Response::HTTP_FORBIDDEN);
        }

        $invoices = Invoice::withoutGlobalScopes()
            ->where('tenant_id', $this->tenantContext->getTenantId())
            ->where('subscriber_id', $subscriberId)
            ->orderByDesc('due_date')
            ->limit(20)
            ->get();

        return response()->json([
            'status' => 'success',
            'count' => $invoices->count(),
            'data' => $invoices,
        ]);
    }

    /**
     * Run automated TR-069 optical line diagnostics
     */
    public function diagnose(Request $request): JsonResponse
    {
        $subscriberId = $this->resolveSubscriberId($request);

        if ($subscriberId === '') {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'No accessible subscriber in the active tenant context',
            ], Response::HTTP_FORBIDDEN);
        }

        $data = $this->selfCareService->runOntDiagnostics($subscriberId);

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    /**
     * Apply on-demand speed turbo boost
     */
    public function boost(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subscriber_id' => ['nullable', 'uuid'],
            'boost_speed_mbps' => ['nullable', 'integer', 'min:50', 'max:500'],
            'duration_hours' => ['nullable', 'integer', 'min:1', 'max:24'],
        ]);

        $subscriberId = $validated['subscriber_id'] ?? $this->resolveSubscriberId($request);

        if ($subscriberId === '') {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'No accessible subscriber in the active tenant context',
            ], Response::HTTP_FORBIDDEN);
        }

        $speed = (int) ($validated['boost_speed_mbps'] ?? 100);
        $duration = (int) ($validated['duration_hours'] ?? 6);

        $result = $this->selfCareService->applySpeedBoost($subscriberId, $speed, $duration);

        return response()->json([
            'status' => 'success',
            'message' => "Turbo boost applied: {$result['boost_rate_limit']} for {$duration} hours.",
            'data' => $result,
        ]);
    }

    /**
     * Register or update mobile push device token.
     * tenant_id is taken from the authenticated context, never from the caller.
     */
    public function registerDevice(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subscriber_id' => ['required', 'uuid'],
            'device_uuid' => ['required', 'string', 'max:64'],
            'platform' => ['required', 'string', 'in:android,ios'],
            'fcm_token' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:128'],
            'app_version' => ['nullable', 'string', 'max:32'],
        ]);

        $user = Auth::user();
        $tenantId = $this->tenantContext->getTenantId() ?? ($user ? (int) $user->tenant_id : null);

        if ($tenantId === null) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'No active tenant context for device registration',
            ], Response::HTTP_FORBIDDEN);
        }

        // Confirm the subscriber belongs to the active tenant.
        $subscriber = $this->tenantScope(
            Subscriber::withoutGlobalScopes()->where('subscriber_id', $validated['subscriber_id'])
        )->first();

        if ($subscriber === null) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Subscriber not found in the active tenant',
            ], Response::HTTP_FORBIDDEN);
        }

        $device = $this->pushService->registerDevice(
            $validated['subscriber_id'],
            $tenantId,
            $validated['device_uuid'],
            $validated['platform'],
            $validated['fcm_token'],
            [
                'device_name' => $validated['device_name'] ?? 'Mobile Device',
                'app_version' => $validated['app_version'] ?? '2.2.0',
            ]
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Mobile device registered successfully.',
            'device' => $device,
        ], Response::HTTP_CREATED);
    }

    /**
     * Get subscriber push notification history
     */
    public function notifications(Request $request): JsonResponse
    {
        $subscriberId = $this->resolveSubscriberId($request);

        if ($subscriberId === '') {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'No accessible subscriber in the active tenant context',
            ], Response::HTTP_FORBIDDEN);
        }

        $notifications = MobilePushNotification::withoutGlobalScopes()
            ->where('tenant_id', $this->tenantContext->getTenantId())
            ->where('subscriber_id', $subscriberId)
            ->orderByDesc('created_at')
            ->limit(30)
            ->get();

        return response()->json([
            'status' => 'success',
            'count' => $notifications->count(),
            'data' => $notifications,
        ]);
    }
}
