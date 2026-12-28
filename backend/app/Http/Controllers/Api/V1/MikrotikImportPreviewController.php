<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesStrictTenantContext;
use App\Http\Controllers\Controller;
use App\Models\Nas;
use App\Services\Network\MikrotikImportPreviewService;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 3 Task 1: Read-only MikroTik RouterOS import preview endpoint.
 *
 * Strictly scoped to the authenticated actor's tenant_id and authorized via NasPolicy::view.
 */
class MikrotikImportPreviewController extends Controller
{
    use ResolvesStrictTenantContext;

    public function __construct(
        private readonly MikrotikImportPreviewService $previewService,
        private readonly RbacService $rbacService,
    ) {}

    public function show(Request $request, int $nasId): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $user = Auth::user();
        if ($user === null) {
            abort(Response::HTTP_UNAUTHORIZED, 'Authentication required.');
        }

        $isSuperAdmin = $this->rbacService->normalizeRole((string) $user->role) === RbacService::ROLE_SUPER_ADMIN;
        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);

        PostgresTenantGuc::set($tenantId);

        /** @var Nas|null $nas */
        $nas = Nas::withoutGlobalScopes()
            ->where('id', $nasId)
            ->where('tenant_id', $tenantId)
            ->first();

        if ($nas === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'NAS router not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        Gate::forUser($user)->authorize('view', $nas);

        if (! $isSuperAdmin && (int) $nas->tenant_id !== (int) $user->tenant_id) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Cross-tenant access denied.',
            ], Response::HTTP_FORBIDDEN);
        }

        $preview = $this->previewService->previewForNas($nas);

        return response()->json([
            'status' => 'success',
            'data' => $preview,
        ]);
    }
}
