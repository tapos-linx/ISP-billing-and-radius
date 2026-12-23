<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Persistent Filament tenant middleware that binds TenantContext and the
 * Citus 12.1.3-compatible PostgreSQL `app.current_tenant_id` GUC after
 * Filament resolves the active tenant, and resets both on terminate().
 *
 * Per docs/database/P0_14_CITUS_RLS_AND_RESHARDING_RUNBOOK.md (§1.8):
 *  - Inside active DB transactions, PostgresTenantGuc::set() emits
 *    `SET LOCAL citus.propagate_set_commands = 'local'` + `SET LOCAL app.current_tenant_id = '<int>'`.
 *  - Outside transactions, it emits session `SET` and terminate() always runs
 *    `RESET` via PostgresTenantGuc::reset() so pooled connections never leak tenant state.
 */
class BindFilamentTenantPostgresGuc
{
    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = Auth::user();
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            // Non-SuperAdmin users must never proceed without an active tenant.
            if ($user !== null && ! $user->isSuperAdmin()) {
                $this->tenantContext->reset();
                abort(Response::HTTP_FORBIDDEN, 'Valid tenant context is required.');
            }

            $this->tenantContext->reset();

            return $next($request);
        }

        $rawKey = $tenant->getKey();
        if (! is_int($rawKey) && ! (is_string($rawKey) && ctype_digit($rawKey))) {
            $this->tenantContext->reset();
            abort(Response::HTTP_FORBIDDEN, 'Invalid tenant identifier.');
        }

        $tenantId = (int) $rawKey;
        if ($tenantId <= 0) {
            $this->tenantContext->reset();
            abort(Response::HTTP_FORBIDDEN, 'Tenant ID must be a positive integer.');
        }

        if ($user !== null && ! $user->isSuperAdmin()) {
            if ($user->tenant_id === null || (int) $user->tenant_id !== $tenantId) {
                $this->tenantContext->reset();
                abort(Response::HTTP_FORBIDDEN, 'Cross-tenant access denied.');
            }
        }

        if ($user !== null) {
            $this->tenantContext->setFromUser($user, $user->isSuperAdmin() ? $tenantId : null);
        } else {
            $this->tenantContext->setTenantId($tenantId);
            $this->tenantContext->setSuperAdmin(false);
        }

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->tenantContext->reset();
        PostgresTenantGuc::reset();
    }
}
