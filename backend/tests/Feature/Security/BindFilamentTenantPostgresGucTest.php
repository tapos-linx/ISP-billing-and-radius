<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Http\Middleware\BindFilamentTenantPostgresGuc;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Verifies BindFilamentTenantPostgresGuc middleware registration, fail-closed
 * tenant validation, Citus 12.1.3-compatible GUC binding, and terminate() reset.
 */
class BindFilamentTenantPostgresGucTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setTenant(null);
        Auth::forgetUser();
        app(TenantContext::class)->reset();
    }

    protected function tearDown(): void
    {
        Filament::setTenant(null);
        Auth::forgetUser();
        app(TenantContext::class)->reset();
        PostgresTenantGuc::reset();
        parent::tearDown();
    }

    private function makeUser(string $role, ?int $tenantId): User
    {
        $user = new User;
        $user->forceFill([
            'id' => random_int(100000, 999999),
            'name' => "{$role} User",
            'email' => Str::lower($role).'.'.Str::random(6).'@example.isp',
            'role' => $role,
            'tenant_id' => $tenantId,
            'status' => 'active',
        ]);

        return $user;
    }

    private function makeTenantModel(mixed $id): Tenant
    {
        $tenant = new Tenant;
        $tenant->forceFill(['id' => $id, 'name' => 'Test Tenant']);

        return $tenant;
    }

    #[Test]
    public function middleware_is_registered_persistently_on_admin_panel(): void
    {
        $panel = Filament::getPanel('admin');
        $tenantMiddleware = $panel->getTenantMiddleware();

        $this->assertContains(
            BindFilamentTenantPostgresGuc::class,
            $tenantMiddleware,
            'BindFilamentTenantPostgresGuc must be registered via ->tenantMiddleware(..., isPersistent: true).'
        );
    }

    #[Test]
    public function binds_and_resets_tenant_guc_for_valid_user_and_super_admin(): void
    {
        $middleware = app(BindFilamentTenantPostgresGuc::class);
        $context = app(TenantContext::class);
        $request = Request::create('/admin/1', 'GET');
        $response = new Response('ok', 200);

        $tenant1 = $this->makeTenantModel(1);
        Auth::setUser($this->makeUser(RbacService::ROLE_TENANT_ADMIN, 1));
        Filament::setTenant($tenant1);

        $capturedTenantId = null;
        $capturedGuc = null;
        $capturedProp = null;

        $middleware->handle($request, function () use ($context, &$capturedTenantId, &$capturedGuc, &$capturedProp, $response): Response {
            $capturedTenantId = $context->getTenantId();
            if (DB::connection()->getDriverName() === 'pgsql') {
                $capturedGuc = DB::selectOne("SELECT current_setting('app.current_tenant_id', true) AS val")->val ?? null;
                $hasCitus = DB::selectOne("SELECT 1 AS ok FROM pg_settings WHERE name = 'citus.propagate_set_commands' LIMIT 1") !== null;
                if ($hasCitus) {
                    $capturedProp = DB::selectOne("SELECT current_setting('citus.propagate_set_commands', true) AS val")->val ?? null;
                }
            }

            return $response;
        });

        $this->assertSame(1, $capturedTenantId);
        if (DB::connection()->getDriverName() === 'pgsql') {
            $this->assertSame('1', $capturedGuc);
            if ($capturedProp !== null) {
                $this->assertSame('local', $capturedProp);
            }
        }

        // terminate() must clear both TenantContext and PostgreSQL GUC
        $middleware->terminate($request, $response);
        $this->assertNull($context->getTenantId());
        if (DB::connection()->getDriverName() === 'pgsql') {
            $after = DB::selectOne("SELECT current_setting('app.current_tenant_id', true) AS val")->val ?? null;
            $this->assertContains($after, [null, '']);
        }

        // SuperAdmin can access another tenant ID cleanly
        $tenant2 = $this->makeTenantModel(2);
        Auth::setUser($this->makeUser(RbacService::ROLE_SUPER_ADMIN, null));
        Filament::setTenant($tenant2);

        $superCaptured = null;
        $middleware->handle($request, function () use ($context, &$superCaptured, $response): Response {
            $superCaptured = $context->getTenantId();

            return $response;
        });
        $this->assertSame(2, $superCaptured);

        $middleware->terminate($request, $response);
        $this->assertNull($context->getTenantId());
    }

    #[Test]
    public function rejects_non_positive_invalid_missing_and_cross_tenant_contexts_fail_closed(): void
    {
        $middleware = app(BindFilamentTenantPostgresGuc::class);
        $context = app(TenantContext::class);
        $request = Request::create('/admin/bad', 'GET');
        $next = fn (): Response => new Response('should-not-run', 200);

        // 1. Invalid tenant IDs: 0, -5, 'abc'
        Auth::setUser($this->makeUser(RbacService::ROLE_SUPER_ADMIN, null));
        foreach ([0, -5, 'abc'] as $badId) {
            Filament::setTenant($this->makeTenantModel($badId));
            try {
                $middleware->handle($request, $next);
                $this->fail('Expected 403 HttpException for invalid tenant ID: '.var_export($badId, true));
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
                $this->assertNull($context->getTenantId());
            }
        }

        // 2. Non-SuperAdmin with null Filament tenant fails closed (403)
        Auth::setUser($this->makeUser(RbacService::ROLE_TENANT_ADMIN, 1));
        Filament::setTenant(null);
        try {
            $middleware->handle($request, $next);
            $this->fail('Expected 403 HttpException for non-SuperAdmin with null Filament tenant.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // 3. Cross-tenant mismatch fails closed (403)
        Auth::setUser($this->makeUser(RbacService::ROLE_TENANT_ADMIN, 1));
        Filament::setTenant($this->makeTenantModel(2));
        try {
            $middleware->handle($request, $next);
            $this->fail('Expected 403 HttpException for cross-tenant Filament tenant.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
            $this->assertNull($context->getTenantId());
        }
    }
}
