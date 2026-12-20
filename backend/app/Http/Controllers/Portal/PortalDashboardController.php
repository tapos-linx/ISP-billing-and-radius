<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Services\SelfCare\SubscriberUsageService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

class PortalDashboardController extends Controller
{
    public function __construct(
        protected SubscriberUsageService $usageService,
        protected TenantContext $tenantContext
    ) {}

    /**
     * Scope a subscribers-table query to the active tenant unless SuperAdmin
     * has a global (tenantId === null) context.
     *
     * The tenant boundary comes from the request-scoped TenantContext, which the
     * auth.token.optional middleware on this route binds whenever the caller
     * presents a Bearer token. An authenticated tenant actor is therefore
     * confined to their own tenant's subscribers; a caller with no token is the
     * public self-care portal path, which serves the requested subscriber.
     */
    protected function tenantScope(QueryBuilder $builder): QueryBuilder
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
     * Render the React/Inertia Subscriber Self-Care Portal Dashboard.
     */
    public function index(Request $request): InertiaResponse
    {
        $subscriberId = (string) ($request->query('subscriber_id') ?? $request->header('X-Subscriber-Id') ?? '');
        $subscriber = null;

        if ($subscriberId !== '') {
            $subscriber = $this->tenantScope(DB::table('subscribers'))
                ->where('subscriber_id', $subscriberId)
                ->first();
        }

        if (! $subscriber) {
            $subscriber = $this->tenantScope(DB::table('subscribers'))->first();
            $subscriberId = $subscriber && isset($subscriber->subscriber_id) ? (string) $subscriber->subscriber_id : 'demo-subscriber-01';
        }

        $statusData = $this->resolveStatusPayload($subscriberId, $subscriber);

        return Inertia::render('Portal/SubscriberDashboard', [
            'initialData' => $statusData,
        ]);
    }

    /**
     * JSON Telemetry Endpoint for Subscriber Status & Usage.
     */
    public function status(Request $request): JsonResponse
    {
        $user = Auth::user();

        $subscriberId = (string) ($request->query('subscriber_id') ?? $request->header('X-Subscriber-Id') ?? '');
        $subscriber = null;

        if ($subscriberId !== '') {
            $subscriber = $this->tenantScope(DB::table('subscribers'))
                ->where('subscriber_id', $subscriberId)
                ->first();

            if ($subscriber !== null && $user !== null && ! $this->tenantContext->isSuperAdmin()) {
                if (isset($subscriber->tenant_id) && (int) $subscriber->tenant_id !== (int) $user->tenant_id) {
                    return response()->json([
                        'error' => 'Forbidden',
                        'message' => 'Cross-tenant subscriber access strictly prohibited',
                    ], Response::HTTP_FORBIDDEN);
                }
            }
        }

        if (! $subscriber) {
            $username = (string) $request->query('username', '');
            if ($username !== '') {
                $subscriber = $this->tenantScope(DB::table('subscribers'))
                    ->where('username', $username)
                    ->first();
            }
        }

        if (! $subscriber) {
            $username = (string) $request->query('username', '');
            if ($username !== '') {
                $subscriber = $this->tenantScope(DB::table('subscribers'))
                    ->where('username', $username)
                    ->first();
            }
        }

        if (! $subscriber) {
            $subscriber = $this->tenantScope(DB::table('subscribers'))->first();
            if ($subscriber) {
                $subscriberId = (string) ($subscriber->subscriber_id ?? 'demo-subscriber-01');
            } else {
                $subscriberId = 'demo-subscriber-01';
            }
        } else {
            $subscriberId = (string) ($subscriber->subscriber_id ?? 'unknown');
        }

        $payload = $this->resolveStatusPayload($subscriberId, $subscriber);

        return response()->json($payload);
    }

    /**
     * @return array<string, mixed>
     */
    protected function resolveStatusPayload(string $subscriberId, ?object $subscriber): array
    {
        $username = $subscriber && isset($subscriber->username) ? (string) $subscriber->username : 'subscriber_guest';
        $dunningState = $subscriber && isset($subscriber->dunning_state) ? (string) $subscriber->dunning_state : 'active';
        $status = $subscriber && isset($subscriber->status) ? (string) $subscriber->status : 'active';
        $plan = $subscriber && isset($subscriber->bandwidth_profile) ? (string) $subscriber->bandwidth_profile : '50M/50M Fiber Fast';
        $expiresAt = $subscriber && isset($subscriber->expires_at) ? (string) $subscriber->expires_at : null;

        $daysRemaining = 0;
        if ($expiresAt !== null) {
            $exp = Carbon::parse($expiresAt);
            $daysRemaining = max(0, (int) now()->diffInDays($exp, false));
        }

        $tenantId = $subscriber && isset($subscriber->tenant_id) ? (int) $subscriber->tenant_id : 0;
        $activeSession = null;
        if ($tenantId > 0) {
            $activeSession = DB::transaction(function () use ($username, $tenantId): ?object {
                PostgresTenantGuc::set($tenantId);

                return DB::table('radacct')
                    ->where('username', $username)
                    ->where('tenant_id', $tenantId)
                    ->whereNull('acctstoptime')
                    ->first();
            });
        }

        $isOnline = $activeSession !== null;
        $activeIp = $activeSession && isset($activeSession->framedipaddress) ? (string) $activeSession->framedipaddress : null;

        $ont = DB::table('ont_devices')
            ->where('subscriber_id', $subscriberId)
            ->first();

        $rxPowerDbm = $ont && isset($ont->rx_power_dbm) ? (float) $ont->rx_power_dbm : -19.4;

        $usage = $this->usageService->getMonthlySummary($subscriberId);

        return [
            'subscriber_id' => $subscriberId,
            'username' => $username,
            'status' => $status,
            'dunning_state' => $dunningState,
            'speed_tier' => $plan,
            'is_online' => $isOnline,
            'active_ip' => $activeIp,
            'expires_at' => $expiresAt,
            'days_remaining' => $daysRemaining,
            'optical_rx_dbm' => $rxPowerDbm,
            'usage' => [
                'download_bytes' => $usage['download_bytes'],
                'upload_bytes' => $usage['upload_bytes'],
                'total_bytes' => $usage['total_bytes'],
                'download_gb' => $usage['download_gb'],
                'upload_gb' => $usage['upload_gb'],
                'total_gb' => $usage['total_gb'],
                'uptime_hours' => $usage['total_uptime_hours'],
                'billing_period' => $usage['billing_period'],
            ],
            'timestamp' => now()->toIso8601String(),
        ];
    }
}
