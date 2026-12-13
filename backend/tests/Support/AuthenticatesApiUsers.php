<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Support\Str;

/**
 * Creates API actors for routes guarded by the auth.token middleware.
 *
 * The middleware looks up users by the HMAC hash of the presented Bearer
 * token, and api_token is deliberately not mass-assignable (P1-03), so the
 * token must be assigned through the model mutator before persisting.
 */
trait AuthenticatesApiUsers
{
    /**
     * Create an active API actor and return its Authorization header.
     *
     * @return array<string, string>
     */
    protected function apiAuthHeaders(
        string $role = RbacService::ROLE_SUPER_ADMIN,
        int $tenantId = 1
    ): array {
        $token = 'tok_'.Str::lower($role).'_'.Str::random(8);

        $user = User::create([
            'name' => 'Actor '.$token,
            'email' => 'actor_'.$token.'@example.test',
            'password' => 'ActorPass2026!',
            'role' => $role,
            'status' => 'active',
            'tenant_id' => $tenantId,
        ]);
        $user->api_token = $token;
        $user->save();

        return ['Authorization' => 'Bearer '.$token];
    }
}
