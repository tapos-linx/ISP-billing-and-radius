<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Jobs\Middleware\BindTenantContextMiddleware;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class TenantWorkerContextLeakTest extends TestCase
{
    public function test_failed_job_cannot_leak_into_the_next_job_on_the_same_connection(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL session settings.');
        }

        $middleware = new BindTenantContextMiddleware;
        $context = app(TenantContext::class);
        $context->setSuperAdmin(true);
        $context->setRegionId(8);
        $level = DB::transactionLevel();

        try {
            $middleware((object) ['tenantId' => 11], function () use ($context): void {
                $this->assertBound(11);
                $context->setRegionId(9);
                DB::beginTransaction();
                DB::select('SELECT 1 / 0');
            });
            $this->fail('Expected division by zero.');
        } catch (QueryException $e) {
            $this->assertSame('22012', $e->errorInfo[0]);
        }

        $this->assertSame($level, DB::transactionLevel());
        $this->assertBound(null);
        $middleware((object) ['tenantId' => 22], function (): void {
            $this->assertBound(22);
        });
        $this->assertBound(null);

        $context->setTenantId(33);
        try {
            $middleware((object) ['tenantId' => 0], function (): void {
                $this->fail('Invalid job ran.');
            });
            $this->fail('Invalid job accepted.');
        } catch (InvalidArgumentException) {
            $this->assertBound(null);
        }
    }

    private function assertBound(?int $tenantId): void
    {
        $context = app(TenantContext::class);
        $this->assertSame($tenantId, $context->getTenantId());
        $this->assertNull($context->getRegionId());
        $this->assertFalse($context->isSuperAdmin());
        $this->assertSame($tenantId, DB::scalar("SELECT NULLIF(current_setting('app.current_tenant_id', true), '')::bigint"));
        $this->assertSame('false', DB::scalar("SELECT current_setting('app.is_super_admin', true)"));
    }
}
