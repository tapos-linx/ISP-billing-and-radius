<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\NetworkSyncRequest;
use App\Models\NetworkSyncEvent;
use App\Services\Network\NetworkSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Phase 4: Network Sync History & Retry Controller
 *
 * Handles network synchronization history and retry operations
 * for external devices (MikroTik, OLT, etc.).
 */
class NetworkSyncController extends Controller
{
    protected NetworkSyncService $networkSyncService;

    public function __construct(NetworkSyncService $networkSyncService)
    {
        $this->networkSyncService = $networkSyncService;
    }

    /**
     * List network sync events.
     */
    public function index(): JsonResponse
    {
        $tenantId = (int) Auth::user()->tenant_id;
        $status = request('status');

        $events = $this->networkSyncService->getEventsByTenant($tenantId, $status);

        return response()->json([
            'success' => true,
            'data' => $events->map(function (NetworkSyncEvent $event) {
                return [
                    'id' => $event->id,
                    'device_id' => $event->device_id,
                    'device_type' => $event->device_type,
                    'sync_type' => $event->sync_type,
                    'status' => $event->status,
                    'processed' => $event->processed,
                    'created_at' => $event->created_at?->toISOString() ?? null,
                    'error_message' => $event->error_message,
                ];
            }),
            'error' => null,
        ], 200);
    }

    /**
     * Store a new network sync event.
     */
    public function store(NetworkSyncRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $event = $this->networkSyncService->syncFromDevice(
            [
                'device_id' => $validated['device_id'],
                'device_type' => $validated['device_type'],
                'sync_type' => $validated['sync_type'],
                'tenant_id' => $validated['tenant_id'] ?? null,
                // Include other relevant fields from the request
            ],
            $validated['device_type']
        );

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $event->id,
                'device_id' => $event->device_id,
                'device_type' => $event->device_type,
                'sync_type' => $event->sync_type,
                'status' => $event->status,
                'created_at' => $event->created_at?->toISOString() ?? null,
            ],
            'error' => null,
        ], 201);
    }

    /**
     * Show a specific sync event.
     */
    public function show(string $syncId): JsonResponse
    {
        $tenantId = (int) Auth::user()->tenant_id;
        $event = NetworkSyncEvent::where('tenant_id', $tenantId)
            ->where('id', $syncId)
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $event->id,
                'device_id' => $event->device_id,
                'device_type' => $event->device_type,
                'sync_type' => $event->sync_type,
                'status' => $event->status,
                'processed' => $event->processed,
                'raw_data' => $event->raw_data,
                'error_message' => $event->error_message,
                'created_at' => $event->created_at?->toISOString() ?? null,
                'updated_at' => $event->updated_at?->toISOString() ?? null,
            ],
            'error' => null,
        ], 200);
    }

    /**
     * Retry a failed sync event.
     */
    public function retry(string $syncId): JsonResponse
    {
        $tenantId = (int) Auth::user()->tenant_id;
        $event = NetworkSyncEvent::where('tenant_id', $tenantId)
            ->where('id', $syncId)
            ->firstOrFail();

        $retryable = $this->networkSyncService->retrySync($event);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $retryable->id,
                'device_id' => $retryable->device_id,
                'device_type' => $retryable->device_type,
                'sync_type' => $retryable->sync_type,
                'status' => $retryable->status,
                'processed' => $retryable->processed,
                'error_message' => $retryable->error_message,
            ],
            'error' => null,
        ], 202);
    }

    /**
     * Get statistics for network sync.
     */
    public function statistics(): JsonResponse
    {
        $tenantId = (int) Auth::user()->tenant_id;
        $stats = $this->networkSyncService->getStatistics();

        // Filter by tenant if needed - the service method doesn't filter by tenant
        // We'll count manually
        $tenantStats = [
            'total' => NetworkSyncEvent::where('tenant_id', $tenantId)->count(),
            'completed' => NetworkSyncEvent::where('tenant_id', $tenantId)
                ->where('status', 'completed')->count(),
            'failed' => NetworkSyncEvent::where('tenant_id', $tenantId)
                ->where('status', 'failed')->count(),
            'processing' => NetworkSyncEvent::where('tenant_id', $tenantId)
                ->where('status', 'processing')->count(),
        ];

        return response()->json([
            'success' => true,
            'data' => array_merge($stats, $tenantStats),
            'error' => null,
        ], 200);
    }

    /**
     * Get retryable sync events.
     */
    public function retryable(): JsonResponse
    {
        $tenantId = (int) Auth::user()->tenant_id;
        $events = NetworkSyncEvent::where('tenant_id', $tenantId)
            ->where('status', 'failed')
            ->whereNotNull('error_message')
            ->orderBy('created_at', 'asc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $events->map(function (NetworkSyncEvent $event) {
                return [
                    'id' => $event->id,
                    'device_id' => $event->device_id,
                    'device_type' => $event->device_type,
                    'sync_type' => $event->sync_type,
                    'status' => $event->status,
                    'error_message' => $event->error_message,
                    'created_at' => $event->created_at?->toISOString() ?? null,
                ];
            }),
            'error' => null,
        ], 200);
    }
}
