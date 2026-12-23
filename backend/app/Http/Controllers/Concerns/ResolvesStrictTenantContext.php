<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reusable fail-closed tenant resolver eliminating hardcoded `?? 1` fallbacks.
 *
 * - Non-SuperAdmin users must carry a non-null `tenant_id`; any mismatched
 *   requested `tenant_id` is rejected with HTTP 403 (anti-IDOR).
 * - SuperAdmin users must resolve an explicit request, TenantContext, or user
 *   `tenant_id`; missing context fails closed with HTTP 403 (never falls back to 1).
 */
trait ResolvesStrictTenantContext
{
    /**
     * Strictly resolve the active tenant ID for a controller action.
     */
    protected function resolveStrictTenantId(
        ?Request $request = null,
        mixed $requestedTenantId = null,
        bool $allowUnauthenticatedExplicit = false,
    ): int {
        $req = $request ?? request();
        $rawRequested = $requestedTenantId;

        if ($rawRequested === null) {
            $rawRequested = $req->query('tenant_id') ?? $req->input('tenant_id');
        }

        $explicitTenantId = is_numeric($rawRequested) ? (int) $rawRequested : null;
        $user = Auth::user();

        if ($user === null) {
            if ($allowUnauthenticatedExplicit) {
                if ($explicitTenantId === null || $explicitTenantId <= 0) {
                    abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Explicit tenant_id is required.');
                }

                return $explicitTenantId;
            }

            abort(Response::HTTP_FORBIDDEN, 'Tenant context is required.');
        }

        $isSuperAdmin = app(RbacService::class)->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN;

        if (! $isSuperAdmin) {
            if ($user->tenant_id === null) {
                abort(Response::HTTP_FORBIDDEN, 'Tenant context is required.');
            }

            $userTenantId = (int) $user->tenant_id;
            if ($explicitTenantId !== null && $explicitTenantId !== $userTenantId) {
                abort(Response::HTTP_FORBIDDEN, 'Cross-tenant access denied.');
            }

            return $userTenantId;
        }

        $contextTenantId = app(TenantContext::class)->getTenantId();
        $resolved = $explicitTenantId ?? $contextTenantId ?? ($user->tenant_id !== null ? (int) $user->tenant_id : null);

        if ($resolved === null || $resolved <= 0) {
            abort(Response::HTTP_FORBIDDEN, 'Tenant context is required.');
        }

        return $resolved;
    }
}
