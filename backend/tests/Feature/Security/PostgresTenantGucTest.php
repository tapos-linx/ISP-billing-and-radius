<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

/**
 * Verifies centralized Citus 12.1.3-compatible PostgreSQL tenant GUC handling:
 *  - strict positive-integer validation (fails closed on <= 0)
 *  - transaction-local SET LOCAL + citus.propagate_set_commands = 'local'
 *  - session-level SET / RESET outside transactions
 *  - zero leftover direct set_config('app.current_tenant_id', ...) calls in app/
 */
class PostgresTenantGucTest extends TestCase
{
    protected function connectionsToTransact(): array
    {
        return [];
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        PostgresTenantGuc::clear();
        parent::tearDown();
    }

    #[Test]
    public function rejects_non_positive_tenant_ids_fail_closed(): void
    {
        foreach ([0, -1, -999] as $invalid) {
            try {
                PostgresTenantGuc::set($invalid);
                $this->fail("Expected InvalidArgumentException for tenant ID {$invalid}");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('positive integer', $e->getMessage());
            }
        }
    }

    #[Test]
    public function sets_and_clears_transaction_local_guc_with_citus_propagation(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL driver required.');
        }

        PostgresTenantGuc::clear();

        DB::beginTransaction();
        try {
            PostgresTenantGuc::set(7);

            $tenantVal = DB::selectOne("SELECT current_setting('app.current_tenant_id', true) AS val");
            $this->assertSame('7', $tenantVal->val ?? null);

            $hasCitus = DB::selectOne(
                "SELECT 1 AS ok FROM pg_settings WHERE name = 'citus.propagate_set_commands' LIMIT 1"
            ) !== null;
            if ($hasCitus) {
                $propVal = DB::selectOne("SELECT current_setting('citus.propagate_set_commands', true) AS val");
                $this->assertSame('local', $propVal->val ?? null);
            }

            PostgresTenantGuc::clear();
            $clearedVal = DB::selectOne("SELECT current_setting('app.current_tenant_id', true) AS val");
            $this->assertSame('', $clearedVal->val ?? null);
        } finally {
            DB::rollBack();
        }

        // After rollback, transaction-local GUC must not leak to the session.
        $afterRollback = DB::selectOne("SELECT current_setting('app.current_tenant_id', true) AS val");
        $this->assertContains($afterRollback->val ?? null, [null, '']);
    }

    #[Test]
    public function sets_and_resets_session_guc_outside_transactions(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL driver required.');
        }

        $this->assertSame(0, DB::transactionLevel());

        $context = app(TenantContext::class);
        $context->setTenantId(11);

        $tenantVal = DB::selectOne("SELECT current_setting('app.current_tenant_id', true) AS val");
        $this->assertSame('11', $tenantVal->val ?? null);

        $hasCitus = DB::selectOne(
            "SELECT 1 AS ok FROM pg_settings WHERE name = 'citus.propagate_set_commands' LIMIT 1"
        ) !== null;
        if ($hasCitus) {
            $propVal = DB::selectOne("SELECT current_setting('citus.propagate_set_commands', true) AS val");
            $this->assertSame('local', $propVal->val ?? null);
        }

        // reset() calls PostgresTenantGuc::clear() -> RESET both GUCs
        $context->reset();
        $clearedVal = DB::selectOne("SELECT current_setting('app.current_tenant_id', true) AS val");
        $this->assertContains($clearedVal->val ?? null, [null, '']);

        if ($hasCitus) {
            $resetProp = DB::selectOne("SELECT current_setting('citus.propagate_set_commands', true) AS val");
            $this->assertSame('none', $resetProp->val ?? null);
        }

        // Setting non-positive tenant ID on TenantContext must fail closed (clear GUC, never set '0').
        $context->setTenantId(0);
        $zeroVal = DB::selectOne("SELECT current_setting('app.current_tenant_id', true) AS val");
        $this->assertContains($zeroVal->val ?? null, [null, '']);
        $context->reset();
    }

    #[Test]
    public function no_direct_set_config_calls_for_tenant_guc_remain_in_app(): void
    {
        $offenders = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path()));

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $contents = (string) file_get_contents($file->getPathname());
            if (str_contains($contents, "set_config('app.current_tenant_id'") || str_contains($contents, 'set_config("app.current_tenant_id"')) {
                $offenders[] = $file->getPathname();
            }
        }

        $this->assertSame([], $offenders, 'Use PostgresTenantGuc instead of direct set_config(app.current_tenant_id).');
    }
}
