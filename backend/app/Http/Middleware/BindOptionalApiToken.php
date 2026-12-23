<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Tenant\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bind tenant context from a Bearer API token when one is presented.
 *
 * The subscriber self-care portal endpoints are public by design: a subscriber
 * looks up their own status without an account. When a caller DOES present a
 * valid token, however, the request must be scoped to that actor's tenant
 * before any record is read — otherwise an authenticated tenant actor could
 * read another tenant's subscriber by supplying their subscriber_id.
 *
 * Behaviour, mirroring AuthenticateApiToken for the token-bearing path:
 *  - no token: the request stays public and no tenant boundary is established;
 *  - valid token: Auth user + TenantContext are bound, SuperAdmin X-Tenant-ID
 *    overrides included;
 *  - invalid token, or a non-SuperAdmin cross-tenant override attempt: rejected.
 */
class BindOptionalApiToken
{
    public function __construct(
        private readonly TenantContext $tenantContext
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->resolveToken($request);

        if ($token === null || $token === '') {
            return $next($request);
        }

        $tokenHash = User::hashApiToken($token);

        $user = User::where('api_token', $tokenHash)
            ->where('status', 'active')
            ->first();

        if ($user === null || ! $user->verifyApiToken($token)) {
            return response()->json([
                'error' => 'Unauthenticated',
                'message' => 'Invalid or expired API token',
            ], Response::HTTP_UNAUTHORIZED);
        }

        Auth::setUser($user);

        $requestedTenantId = $request->header('X-Tenant-ID');
        $overrideTenantId = null;

        if ($requestedTenantId !== null && $requestedTenantId !== '') {
            $requestedId = (int) $requestedTenantId;
            if ($user->isSuperAdmin()) {
                $overrideTenantId = $requestedId;
            } elseif ($requestedId !== (int) $user->tenant_id) {
                return response()->json([
                    'error' => 'Forbidden',
                    'message' => 'Cross-tenant impersonation is restricted to SuperAdmin',
                ], Response::HTTP_FORBIDDEN);
            }
        }

        $this->tenantContext->setFromUser($user, $overrideTenantId);

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->tenantContext->reset();
    }

    private function resolveToken(Request $request): ?string
    {
        $authHeader = $request->header('Authorization');
        if ($authHeader && str_starts_with($authHeader, 'Bearer ')) {
            return trim(substr($authHeader, 7));
        }

        return $request->header('X-Api-Token')
            ?: $request->query('api_token');
    }
}
