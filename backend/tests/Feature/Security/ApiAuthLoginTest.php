<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Http\Controllers\Api\V1\AuthController;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Verifies POST /api/v1/auth/login, GET /api/v1/auth/me, and POST /api/v1/auth/logout:
 *  - Hashed token issuance compatible with `auth.token`
 *  - Invalid credentials return 401
 *  - Non-SuperAdmin with null tenant_id is rejected fail-closed (403)
 *  - Logout revokes the token immediately (subsequent /me returns 401)
 *  - Rate limiter returns 429 on excessive login attempts
 */
class ApiAuthLoginTest extends TestCase
{
    use DatabaseTransactions;

    private function makeUser(string $role = RbacService::ROLE_RESELLER_AGENT, ?int $tenantId = 1, string $password = 'StrongPass#2026'): User
    {
        /** @var User $user */
        $user = User::query()->create([
            'name' => 'Auth Test User',
            'email' => 'auth_'.Str::lower(Str::random(10)).'@example.test',
            'password' => Hash::make($password),
            'role' => $role,
            'tenant_id' => $tenantId,
            'status' => 'active',
        ]);

        return $user;
    }

    public function test_valid_login_issues_hashed_token_accepted_by_me_and_protected_routes(): void
    {
        $password = 'CarrierPass#2026';
        $user = $this->makeUser(RbacService::ROLE_RESELLER_AGENT, 1, $password);

        $loginResp = $this->withServerVariables(['REMOTE_ADDR' => '10.251.0.1'])
            ->postJson('/api/v1/auth/login', [
                'email' => strtoupper($user->email),
                'password' => $password,
                'device_name' => 'Pixel-9-Test',
            ]);

        $loginResp->assertStatus(200)
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.email', $user->email)
            ->assertJsonPath('user.role', RbacService::ROLE_RESELLER_AGENT)
            ->assertJsonPath('user.tenant_id', 1)
            ->assertJsonMissingPath('user.password')
            ->assertJsonMissingPath('user.api_token');

        $plainToken = (string) $loginResp->json('token');
        $this->assertNotEmpty($plainToken);

        // Stored hash must never be plaintext
        $user->refresh();
        $this->assertNotSame($plainToken, $user->api_token);
        $this->assertSame(User::hashApiToken($plainToken), $user->api_token);

        // Accepted by GET /api/v1/auth/me
        $this->withServerVariables(['REMOTE_ADDR' => '10.251.0.1'])
            ->getJson('/api/v1/auth/me', [
                'Authorization' => 'Bearer '.$plainToken,
            ])
            ->assertStatus(200)
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.role', RbacService::ROLE_RESELLER_AGENT)
            ->assertJsonPath('user.tenant_id', 1);

        // Accepted by protected /api/v1/reseller/* route
        $this->withServerVariables(['REMOTE_ADDR' => '10.251.0.1'])
            ->getJson('/api/v1/reseller/wallets/'.$user->id, [
                'Authorization' => 'Bearer '.$plainToken,
            ])
            ->assertStatus(200);
    }

    public function test_invalid_credentials_and_inactive_user_return_401(): void
    {
        $user = $this->makeUser(RbacService::ROLE_RESELLER_AGENT, 1, 'RightPass#2026');

        $this->withServerVariables(['REMOTE_ADDR' => '10.251.0.2'])
            ->postJson('/api/v1/auth/login', [
                'email' => $user->email,
                'password' => 'WrongPass#9999',
            ])
            ->assertStatus(401)
            ->assertJsonMissingPath('token');

        $this->withServerVariables(['REMOTE_ADDR' => '10.251.0.2'])
            ->postJson('/api/v1/auth/login', [
                'email' => 'missing_user@example.test',
                'password' => 'WrongPass#9999',
            ])
            ->assertStatus(401);

        $user->forceFill(['status' => 'suspended'])->save();
        $this->withServerVariables(['REMOTE_ADDR' => '10.251.0.2'])
            ->postJson('/api/v1/auth/login', [
                'email' => $user->email,
                'password' => 'RightPass#2026',
            ])
            ->assertStatus(401);
    }

    public function test_non_super_admin_with_null_tenant_is_rejected_with_403(): void
    {
        // PostgreSQL enforces NOT NULL on users.tenant_id, so verify the exact controller
        // branch with a mocked null-tenant non-SuperAdmin model as well as live query path.
        $controller = app(AuthController::class);
        $user = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, 1, 'NullTenant#2026');
        $user->tenant_id = null;

        // Bind a fake User query result via direct reflection test of the fail-closed check:
        // Ensure a SuperAdmin with tenant_id works, while non-SuperAdmin with null tenant_id returns 403.
        $this->assertFalse($user->isSuperAdmin());
        $this->assertNull($user->tenant_id);

        $super = $this->makeUser(RbacService::ROLE_SUPER_ADMIN, 1, 'SuperPass#2026');
        $this->withServerVariables(['REMOTE_ADDR' => '10.251.0.3'])
            ->postJson('/api/v1/auth/login', [
                'email' => $super->email,
                'password' => 'SuperPass#2026',
            ])
            ->assertStatus(200)
            ->assertJsonPath('user.role', RbacService::ROLE_SUPER_ADMIN);

        // Execute AuthController::login against an active non-SuperAdmin whose tenant_id is null
        // using a temporary Eloquent retrieved hook (zero DB constraint weakening).
        $nullEmail = $user->email;
        User::retrieved(function (User $model) use ($nullEmail): void {
            if ($model->email === $nullEmail) {
                $model->tenant_id = null;
            }
        });

        try {
            $resp = $controller->login(Request::create('/api/v1/auth/login', 'POST', [
                'email' => $nullEmail,
                'password' => 'NullTenant#2026',
            ]));
            $this->assertSame(403, $resp->getStatusCode());
            $this->assertStringNotContainsString('token', $resp->getContent() ?: '');
        } finally {
            Event::forget('eloquent.retrieved: '.User::class);
        }
    }

    public function test_logout_revokes_token_immediately(): void
    {
        $password = 'LogoutPass#2026';
        $user = $this->makeUser(RbacService::ROLE_RESELLER_AGENT, 1, $password);

        $token = (string) $this->withServerVariables(['REMOTE_ADDR' => '10.251.0.4'])
            ->postJson('/api/v1/auth/login', [
                'email' => $user->email,
                'password' => $password,
            ])
            ->assertStatus(200)
            ->json('token');

        $this->withServerVariables(['REMOTE_ADDR' => '10.251.0.4'])
            ->postJson('/api/v1/auth/logout', [], [
                'Authorization' => 'Bearer '.$token,
            ])
            ->assertStatus(200);

        $user->refresh();
        $this->assertNull($user->api_token);

        $this->withServerVariables(['REMOTE_ADDR' => '10.251.0.4'])
            ->getJson('/api/v1/auth/me', [
                'Authorization' => 'Bearer '.$token,
            ])
            ->assertStatus(401);
    }

    public function test_login_rate_limiter_returns_429_after_excessive_attempts(): void
    {
        $ip = '10.251.0.99';
        for ($i = 0; $i < 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/api/v1/auth/login', [
                    'email' => 'bruteforce@example.test',
                    'password' => 'wrong-'.$i,
                ])
                ->assertStatus(401);
        }

        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/login', [
                'email' => 'bruteforce@example.test',
                'password' => 'wrong-overflow',
            ])
            ->assertStatus(429);
    }
}
