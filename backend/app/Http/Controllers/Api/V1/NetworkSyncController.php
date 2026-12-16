<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\NetworkSyncRequest;
use App\Models\NetworkSyncEvent;
use App\Services\Network\NetworkSyncService;
use Illuminate\Http\JsonResponse;

/**
 * Phase 4: Network Sync History & Retry Controller
 *
 * Manages network synchronization events (OLT, ONU, NAS, CPE) with status
 * tracking, retry, and history viewing.
 */
class NetworkSyncController extends Controller
{
    protected NetworkSyncService $syncService;

    public function __construct(NetworkSyncService $syncService)
    {
        $this->syncService = $syncService;
    }

    /**
     * List network sync events for the current tenant.
     */
    public function index(): JsonResponse
    {
        $deviceType = request('device_type');
        $deviceId = request('device_id');
        $status = request('status');

        $query = NetworkSyncEvent::query();

        if ($deviceType) {
            $query->where('device_type', $deviceType);
        }
        if ($deviceId) {
            $query->where('device_id', $deviceId);
        }
        if ($status) {
            $query->where('status', $status);
        }

        $perPage = min(max(request('per_page', 20), 1), 200);
        $events = $query->orderByDesc('created_at')->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $events->items(),
            'meta' => [
                'page' => $events->currentPage(),
                'per_page' => $events->perPage(),
                'total' => $events->total(),
            ],
            'error' => null,
        ], 200);
    }

    /**
     * Create a new network sync event.
     */
    public function store(NetworkSyncRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $event = $this->syncService->createSyncEvent(
            $validated['device_type'],
            $validated['device_id'],
            $validated['sync_type'],
            $validated['payload'] ?? [],
            $validated['sync_id'] ?? null
        );

        // Attempt immediate sync
        $this->syncService->beginSync($event);

        return response()->json([
            'success' => true,
            'data' => [
                'sync_id' => $event->sync_id,
                'device_type' => $event->device_type,
                'device_id' => $event->device_id,
                'sync_type' => $event->sync_type,
                'status' => $event->status,
            ],
            'error' => null,
        ], 201);
    }

    /**
     * Show a specific sync event.
     */
    public function show(string $syncId): JsonResponse
    {
        $event = NetworkSyncEvent::where('sync_id', $syncId)->first();

        if (! $event) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'Sync event not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $event,
            'error' => null,
        ], 200);
    }

    /**
     * Retry a failed sync event.
     */
    public function retry(string $syncId): JsonResponse
    {
        $event = NetworkSyncEvent::where('sync_id', $syncId)->first();

        if (! $event) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'Sync event not found',
            ], 404);
        }

        if ($event->isMaxAttemptsReached()) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'Maximum retry attempts reached',
            ], 400);
        }

        $this->syncService->beginSync($event);

        return response()->json([
            'success' => true,
            'data' => [
                'sync_id' => $event->sync_id,
                'status' => $event->status,
                'attempts' => $event->attempts,
            ],
            'error' => null,
        ], 202);
    }

    /**
     * Get sync statistics.
     */
    public function statistics(): JsonResponse
    {
        $stats = $this->syncService->getStatistics();

        return response()->json([
            'success' => true,
            'data' => $stats,
            'error' => null,
        ], 200);
    }

    /**
     * Get retryable (pending/failed) sync events.
     */
    public function retryable(): JsonResponse
    {
        $events = $this->syncService->getRetryableEvents();

        return response()->json([
            'success' => true,
            'data' => $events,
            'error' => null,
        ], 200);
    }
}
