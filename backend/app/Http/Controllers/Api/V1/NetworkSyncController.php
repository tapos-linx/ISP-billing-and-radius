<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\NetworkSyncRequest;
use App\Models\NetworkSyncEvent;
use App\Services\Network\NetworkSyncService;
use Illuminate\Http\JsonResponse;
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

    private function resolveTenantId(): int
    {
        $user = Auth::user();
        abort_if($user === null, 401, 'Unauthenticated.');

        return (int) $user->tenant_id;
    }

    /**
     * List network sync events.
     */
    public function index(): JsonResponse
    {
        $tenantId = $this->resolveTenantId();
        $status = request('status');

        $events = $this->networkSyncService->getEventsByTenant($tenantId, is_string($status) ? $status : null);
        $data = [];
        foreach ($events as $event) {
            if (! $event instanceof NetworkSyncEvent) {
                continue;
            }
            $data[] = [
                'id' => $event->id,
                'device_id' => $event->device_id,
                'device_type' => $event->device_type,
                'sync_type' => $event->sync_type,
                'status' => $event->status,
                'processed' => $event->processed,
                'created_at' => $event->created_at?->toISOString(),
                'error_message' => $event->error_message,
            ];
        }

        return response()->json([
            'success' => true,
            'data' => $data,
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
                'created_at' => $event->created_at?->toISOString(),
            ],
            'error' => null,
        ], 201);
    }

    /**
     * Show a specific sync event.
     */
    public function show(string $syncId): JsonResponse
    {
        $tenantId = $this->resolveTenantId();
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
                'created_at' => $event->created_at?->toISOString(),
                'updated_at' => $event->updated_at?->toISOString(),
            ],
            'error' => null,
        ], 200);
    }

    /**
     * Retry a failed sync event.
     */
    public function retry(string $syncId): JsonResponse
    {
        $tenantId = $this->resolveTenantId();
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
        $tenantId = $this->resolveTenantId();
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
        $tenantId = $this->resolveTenantId();
        $events = NetworkSyncEvent::where('tenant_id', $tenantId)
            ->where('status', 'failed')
            ->whereNotNull('error_message')
            ->orderBy('created_at', 'asc')
            ->get();

        $data = [];
        foreach ($events as $event) {
            $data[] = [
                'id' => $event->id,
                'device_id' => $event->device_id,
                'device_type' => $event->device_type,
                'sync_type' => $event->sync_type,
                'status' => $event->status,
                'error_message' => $event->error_message,
                'created_at' => $event->created_at?->toISOString(),
            ];
        }

        return response()->json([
            'success' => true,
            'data' => $data,
            'error' => null,
        ], 200);
    }
}
