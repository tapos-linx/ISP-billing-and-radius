<?php

declare(strict_types=1);

namespace Tests\Feature\Import;

use App\Services\Subscriber\ImportApplyRollbackService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class Spec06RollbackConflictGuardTest extends TestCase
{
    use DatabaseTransactions;

    private int $tenantA = 9701;

    private int $tenantB = 9702;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('tenants')->insertOrIgnore([
            [
                'id' => $this->tenantA,
                'name' => 'SPEC06 Conflict Tenant A',
                'slug' => 'spec06-conflict-a-9701',
                'type' => 'reseller',
                'status' => 'active',
            ],
            [
                'id' => $this->tenantB,
                'name' => 'SPEC06 Conflict Tenant B',
                'slug' => 'spec06-conflict-b-9702',
                'type' => 'reseller',
                'status' => 'active',
            ],
        ]);
    }

    public function test_apply_persists_sha256_fingerprint_and_clean_rollback_succeeds(): void
    {
        $subId = (string) Str::uuid();
        $username = 'fp_clean_'.Str::random(6);

        DB::transaction(function () use ($subId, $username): void {
            PostgresTenantGuc::set($this->tenantA);
            DB::table('subscribers')->insert([
                'subscriber_id' => $subId,
                'tenant_id' => $this->tenantA,
                'username' => $username,
                'bandwidth_profile' => '10M/10M',
                'status' => 'active',
                'created_at' => now(),
            ]);
        });

        $svc = app(ImportApplyRollbackService::class);
        $preview = $svc->createPreviewBatch($this->tenantA, [
            ['username' => $username, 'bandwidth_profile' => '30M/30M', 'status' => 'active'],
        ]);
        $svc->apply($this->tenantA, $preview['batch_id']);

        PostgresTenantGuc::set($this->tenantA);
        $fp = DB::table('import_batch_items')
            ->where('tenant_id', $this->tenantA)
            ->where('batch_id', $preview['batch_id'])
            ->value('applied_fingerprint');
        $this->assertIsString($fp);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $fp);

        $rb = $svc->rollback($this->tenantA, $preview['batch_id'], 'Clean rollback');
        $this->assertSame('rolled_back', $rb['status']);
        $this->assertSame(0, $rb['conflicts']);
        $this->assertSame('10M/10M', DB::table('subscribers')->where('tenant_id', $this->tenantA)->where('subscriber_id', $subId)->value('bandwidth_profile'));
    }

    public function test_drifted_state_blocks_rollback_and_force_true_overrides(): void
    {
        $subId = (string) Str::uuid();
        $username = 'fp_drift_'.Str::random(6);

        DB::transaction(function () use ($subId, $username): void {
            PostgresTenantGuc::set($this->tenantA);
            DB::table('subscribers')->insert([
                'subscriber_id' => $subId,
                'tenant_id' => $this->tenantA,
                'username' => $username,
                'bandwidth_profile' => '10M/10M',
                'status' => 'active',
                'created_at' => now(),
            ]);
        });

        $svc = app(ImportApplyRollbackService::class);
        $preview = $svc->createPreviewBatch($this->tenantA, [
            ['username' => $username, 'bandwidth_profile' => '50M/50M', 'status' => 'active'],
        ]);
        $svc->apply($this->tenantA, $preview['batch_id']);

        // Simulate post-apply manual drift on the live subscriber record.
        DB::transaction(function () use ($subId): void {
            PostgresTenantGuc::set($this->tenantA);
            DB::table('subscribers')
                ->where('tenant_id', $this->tenantA)
                ->where('subscriber_id', $subId)
                ->update(['bandwidth_profile' => '100M/100M']);
        });

        // Default rollback (force=false) must fail closed and preserve drifted state.
        $conflict = $svc->rollback($this->tenantA, $preview['batch_id'], 'Should conflict', false);
        $this->assertSame('conflict', $conflict['status']);
        $this->assertSame(1, $conflict['conflicts']);
        $this->assertCount(1, $conflict['conflict_items']);

        PostgresTenantGuc::set($this->tenantA);
        $this->assertSame('100M/100M', DB::table('subscribers')->where('tenant_id', $this->tenantA)->where('subscriber_id', $subId)->value('bandwidth_profile'));
        $this->assertSame('conflict', DB::table('import_batch_items')->where('tenant_id', $this->tenantA)->where('batch_id', $preview['batch_id'])->value('rollback_status'));

        // Explicit force=true overrides conflict and restores prior snapshot.
        $forced = $svc->rollback($this->tenantA, $preview['batch_id'], 'Admin override', true);
        $this->assertSame('rolled_back', $forced['status']);
        $this->assertSame(0, $forced['conflicts']);
        $this->assertSame(1, $forced['restored_updated']);
        $this->assertSame('10M/10M', DB::table('subscribers')->where('tenant_id', $this->tenantA)->where('subscriber_id', $subId)->value('bandwidth_profile'));
    }

    public function test_cross_tenant_rollback_fails_closed_under_rls(): void
    {
        $svc = app(ImportApplyRollbackService::class);
        $previewB = $svc->createPreviewBatch($this->tenantB, [
            ['username' => 'fp_xten_'.Str::random(6), 'bandwidth_profile' => '20M/20M'],
        ]);
        $svc->apply($this->tenantB, $previewB['batch_id']);

        $this->expectException(ModelNotFoundException::class);
        $svc->rollback($this->tenantA, $previewB['batch_id'], 'Cross-tenant attempt', true);
    }
}
