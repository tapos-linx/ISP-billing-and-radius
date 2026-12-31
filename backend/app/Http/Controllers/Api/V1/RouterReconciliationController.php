<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesStrictTenantContext;
use App\Http\Controllers\Controller;
use App\Services\Network\RouterConfigBackupMetadataService;
use App\Services\Network\RouterReconciliationService;
use App\Services\Support\UnifiedSupportViewService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * SPEC-03: Router reconciliation, config backup metadata & unified support view endpoints.
 */
final class RouterReconciliationController extends Controller
{
    use ResolvesStrictTenantContext;

    public function __construct(
        private readonly RouterReconciliationService $reconciliationService,
        private readonly RouterConfigBackupMetadataService $backupMetadataService,
        private readonly UnifiedSupportViewService $supportViewService,
    ) {}

    public function run(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nas_id' => ['required', 'integer', 'min:1'],
            'router_users' => ['present', 'array'],
            'router_users.*.username' => ['required', 'string', 'max:64'],
            'router_users.*.profile' => ['nullable', 'string', 'max:128'],
            'active_sessions' => ['nullable', 'array'],
            'active_sessions.*.username' => ['required', 'string', 'max:64'],
            'active_sessions.*.session_id' => ['nullable', 'string', 'max:128'],
            'include_unassigned' => ['nullable', 'boolean'],
            'tenant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);

        $result = $this->reconciliationService->reconcileSnapshot(
            tenantId: $tenantId,
            nasId: (int) $validated['nas_id'],
            routerUsers: $validated['router_users'],
            activeSessions: $validated['active_sessions'] ?? [],
            includeUnassigned: (bool) ($validated['include_unassigned'] ?? true),
        );

        return response()->json(['status' => 'success', 'data' => $result]);
    }

    public function queue(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'max:24'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'tenant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);
        $items = $this->reconciliationService->listQueue(
            tenantId: $tenantId,
            status: isset($validated['status']) ? (string) $validated['status'] : null,
            limit: (int) ($validated['limit'] ?? 100),
        );

        return response()->json(['status' => 'success', 'data' => $items]);
    }

    public function recordBackup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nas_id' => ['required', 'integer', 'min:1'],
            'checksum_sha256' => ['required', 'string', 'size:64'],
            'byte_size' => ['required', 'integer', 'min:1'],
            'storage_path' => ['required', 'string', 'max:512'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
            'tenant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);

        try {
            $record = $this->backupMetadataService->record(
                tenantId: $tenantId,
                nasId: (int) $validated['nas_id'],
                checksumSha256: (string) $validated['checksum_sha256'],
                byteSize: (int) $validated['byte_size'],
                storagePath: (string) $validated['storage_path'],
                idempotencyKey: isset($validated['idempotency_key']) ? (string) $validated['idempotency_key'] : null,
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'Invalid Input', 'message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json(
            ['status' => 'success', 'data' => $record],
            $record['idempotent_replay'] ? Response::HTTP_OK : Response::HTTP_CREATED
        );
    }

    public function listBackups(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nas_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'tenant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);
        $items = $this->backupMetadataService->listBackups(
            tenantId: $tenantId,
            nasId: isset($validated['nas_id']) ? (int) $validated['nas_id'] : null,
            limit: (int) ($validated['limit'] ?? 50),
        );

        return response()->json(['status' => 'success', 'data' => $items]);
    }

    public function supportView(Request $request, string $username): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);

        try {
            $view = $this->supportViewService->getSubscriberView($tenantId, $username);
        } catch (ModelNotFoundException) {
            return response()->json(['error' => 'Not Found', 'message' => 'Subscriber not found.'], Response::HTTP_NOT_FOUND);
        }

        return response()->json(['status' => 'success', 'data' => $view]);
    }
}
