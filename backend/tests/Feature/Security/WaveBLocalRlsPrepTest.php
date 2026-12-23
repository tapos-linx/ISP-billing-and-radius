<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Jobs\ForceDisconnectSessionJob;
use App\Models\LedgerEntry;
use App\Models\Scopes\TenantScope;
use App\Models\TicketSla;
use App\Services\Ledger\DoubleEntryLedgerService;
use App\Services\Payments\WebhookIdempotencyService;
use App\Services\Radius\RadiusCoaService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Verifies Wave B (5 local non-Citus tables) fail-closed PostgreSQL tenant GUC
 * (`app.current_tenant_id`) and TenantScope / BelongsToTenant wiring ahead of
 * Category B FORCE RLS enablement:
 *  - backup_runs (RunEncryptedBackupCommand)
 *  - noc_action_audits (ForceDisconnectSessionJob)
 *  - payment_webhook_logs (WebhookIdempotencyService)
 *  - ledger_entries (LedgerEntry + DoubleEntryLedgerService)
 *  - ticket_slas (TicketSla)
 */
class WaveBLocalRlsPrepTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    public function test_backup_command_fails_closed_without_tenant_id_and_writes_with_tenant_id(): void
    {
        $failExit = Artisan::call('ops:backup-database', ['--dry-run' => true]);
        $this->assertSame(1, $failExit);
        $this->assertStringContainsString('--tenant-id', Artisan::output());

        $okExit = Artisan::call('ops:backup-database', ['--tenant-id' => 1, '--dry-run' => true]);
        $this->assertSame(0, $okExit);

        $latest = DB::table('backup_runs')->where('tenant_id', 1)->orderByDesc('id')->first();
        $this->assertNotNull($latest);
        $this->assertSame('completed', $latest->status);
    }

    public function test_force_disconnect_job_fails_closed_and_writes_audit_with_tenant_context(): void
    {
        $coaMock = $this->createMock(RadiusCoaService::class);
        $coaMock->expects($this->once())->method('disconnect')->willReturn(true);

        $subId = (string) Str::uuid();
        $job = new ForceDisconnectSessionJob('waveb_user', $subId, 'RLS prep test', 1, 1);
        $job->handle($coaMock);

        $this->assertSame(1, app(TenantContext::class)->getTenantId());
        $this->assertDatabaseHas('noc_action_audits', [
            'tenant_id' => 1,
            'target_id' => $subId,
            'action' => 'force_disconnect_pppoe',
        ]);

        $badJob = new ForceDisconnectSessionJob('waveb_bad', null, 'missing tenant', 1, 0);
        $this->expectException(InvalidArgumentException::class);
        $badJob->handle($this->createMock(RadiusCoaService::class));
    }

    public function test_webhook_idempotency_service_fails_closed_and_records_with_tenant_id(): void
    {
        $service = app(WebhookIdempotencyService::class);
        $key = 'WAVEB-IDEM-'.Str::upper(Str::random(8));

        $service->recordSuccess('bkash', $key, ['trxID' => $key], null, 1);
        $this->assertDatabaseHas('payment_webhook_logs', [
            'gateway' => 'bkash',
            'idempotency_key' => $key,
            'tenant_id' => 1,
            'status' => 'processed',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $service->recordSuccess('bkash', $key.'-BAD', ['trxID' => 'x'], null, 0);
    }

    public function test_ledger_entry_and_ticket_sla_models_carry_tenant_scope(): void
    {
        $this->assertTrue((new LedgerEntry)->hasGlobalScope(TenantScope::class));
        $this->assertTrue((new TicketSla)->hasGlobalScope(TenantScope::class));

        // Verify DoubleEntryLedgerService sets transaction-local app.current_tenant_id
        $capturedGuc = null;
        DB::transaction(function () use (&$capturedGuc): void {
            app(DoubleEntryLedgerService::class)->recordJournalEntry(
                tenantId: 1,
                referenceType: 'waveb_rls_prep',
                referenceId: 'WB-'.Str::random(6),
                debitAccountCode: '1010',
                creditAccountCode: '1100',
                amountBdt: 10.0,
                description: 'Wave B GUC verification'
            );
            $row = DB::selectOne("SELECT current_setting('app.current_tenant_id', true) AS guc");
            $capturedGuc = $row !== null ? (string) $row->guc : null;
        });

        $this->assertSame('1', $capturedGuc);
    }

    public function test_backup_command_works_when_backup_runs_lacks_updated_at_column(): void
    {
        Schema::partialMock()
            ->shouldReceive('hasColumn')
            ->once()
            ->with('backup_runs', 'updated_at')
            ->andReturn(false);

        $exitCode = Artisan::call('ops:backup-database', ['--tenant-id' => 1, '--dry-run' => true]);
        $this->assertSame(0, $exitCode);

        $latest = DB::table('backup_runs')->where('tenant_id', 1)->orderByDesc('id')->first();
        $this->assertNotNull($latest);
        $this->assertSame('completed', $latest->status);
        $this->assertNull($latest->updated_at);
    }
}
