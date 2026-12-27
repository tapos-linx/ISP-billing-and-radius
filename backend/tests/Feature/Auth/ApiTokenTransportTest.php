<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\BindOptionalApiToken;
use App\Models\User;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Tests\TestCase;

/**
 * S0-P1-01: API token transport hardening.
 *
 * Ensures API tokens are accepted strictly via the Authorization: Bearer <token>
 * header and never via query-string parameters (?api_token=... / ?token=...).
 */
class ApiTokenTransportTest extends TestCase
{
    private function makeActiveUserWithToken(string $plaintext): User
    {
        $user = User::create([
            'name' => 'Token Transport User',
            'email' => 'tok_transport_'.Str::random(6).'@example.com',
            'password' => Hash::make('password'),
            'role' => 'SuperAdmin',
            'status' => 'active',
            'tenant_id' => 1,
        ]);
        $user->api_token = $plaintext;
        $user->save();

        return $user;
    }

    public function test_authenticate_api_token_accepts_bearer_header(): void
    {
        $plaintext = 'tok_transport_bearer_'.Str::random(12);
        $user = $this->makeActiveUserWithToken($plaintext);

        $middleware = new AuthenticateApiToken(app(TenantContext::class));
        $next = fn (Request $request): SymfonyResponse => new SymfonyResponse('ok', SymfonyResponse::HTTP_OK);

        $request = Request::create('/', 'GET', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$plaintext,
        ]);

        $response = $middleware->handle($request, $next);

        $this->assertSame(SymfonyResponse::HTTP_OK, $response->getStatusCode());
        $this->assertSame($user->id, Auth::id());
    }

    public function test_authenticate_api_token_rejects_query_param_api_token(): void
    {
        $plaintext = 'tok_transport_q_api_'.Str::random(12);
        $this->makeActiveUserWithToken($plaintext);

        $middleware = new AuthenticateApiToken(app(TenantContext::class));
        $next = fn (Request $request): SymfonyResponse => new SymfonyResponse('ok', SymfonyResponse::HTTP_OK);

        $request = Request::create('/?api_token='.$plaintext, 'GET');

        $response = $middleware->handle($request, $next);

        $this->assertSame(SymfonyResponse::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    public function test_authenticate_api_token_rejects_query_param_token(): void
    {
        $plaintext = 'tok_transport_q_tok_'.Str::random(12);
        $this->makeActiveUserWithToken($plaintext);

        $middleware = new AuthenticateApiToken(app(TenantContext::class));
        $next = fn (Request $request): SymfonyResponse => new SymfonyResponse('ok', SymfonyResponse::HTTP_OK);

        $request = Request::create('/?token='.$plaintext, 'GET');

        $response = $middleware->handle($request, $next);

        $this->assertSame(SymfonyResponse::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    public function test_authenticate_api_token_rejects_x_api_token_header(): void
    {
        $plaintext = 'tok_transport_x_hdr_'.Str::random(12);
        $this->makeActiveUserWithToken($plaintext);

        $middleware = new AuthenticateApiToken(app(TenantContext::class));
        $next = fn (Request $request): SymfonyResponse => new SymfonyResponse('ok', SymfonyResponse::HTTP_OK);

        $request = Request::create('/', 'GET', [], [], [], [
            'HTTP_X_API_TOKEN' => $plaintext,
        ]);

        $response = $middleware->handle($request, $next);

        $this->assertSame(SymfonyResponse::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    public function test_authenticate_api_token_rejects_revoked_token(): void
    {
        $plaintext = 'tok_transport_revoked_'.Str::random(12);
        $user = $this->makeActiveUserWithToken($plaintext);
        $user->api_token = null;
        $user->save();

        $middleware = new AuthenticateApiToken(app(TenantContext::class));
        $next = fn (Request $request): SymfonyResponse => new SymfonyResponse('ok', SymfonyResponse::HTTP_OK);

        $request = Request::create('/', 'GET', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$plaintext,
        ]);

        $response = $middleware->handle($request, $next);

        $this->assertSame(SymfonyResponse::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    public function test_bind_optional_api_token_binds_bearer_header_and_ignores_query_params(): void
    {
        $plaintext = 'tok_opt_transport_'.Str::random(12);
        $user = $this->makeActiveUserWithToken($plaintext);

        $tenantContext = app(TenantContext::class);
        $middleware = new BindOptionalApiToken($tenantContext);
        $next = fn (Request $request): SymfonyResponse => new SymfonyResponse('ok', SymfonyResponse::HTTP_OK);

        // Query param ?api_token=... must be ignored (no Auth user bound).
        Auth::forgetUser();
        $tenantContext->reset();
        $queryRequest = Request::create('/?api_token='.$plaintext, 'GET');
        $queryResponse = $middleware->handle($queryRequest, $next);
        $this->assertSame(SymfonyResponse::HTTP_OK, $queryResponse->getStatusCode());
        $this->assertNull(Auth::user());

        // Query param ?token=... must be ignored (no Auth user bound).
        Auth::forgetUser();
        $tenantContext->reset();
        $tokenQueryRequest = Request::create('/?token='.$plaintext, 'GET');
        $tokenQueryResponse = $middleware->handle($tokenQueryRequest, $next);
        $this->assertSame(SymfonyResponse::HTTP_OK, $tokenQueryResponse->getStatusCode());
        $this->assertNull(Auth::user());

        // Valid Authorization: Bearer header binds Auth user.
        $bearerRequest = Request::create('/', 'GET', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$plaintext,
        ]);
        $bearerResponse = $middleware->handle($bearerRequest, $next);
        $this->assertSame(SymfonyResponse::HTTP_OK, $bearerResponse->getStatusCode());
        $this->assertSame($user->id, Auth::id());
    }
}
