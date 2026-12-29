<?php

declare(strict_types=1);

namespace Tests\Feature\Import;

use App\Models\ImportBatch;
use App\Models\Tenant;
use App\Services\Subscriber\ImportApplyRollbackService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

final class Spec06ImportApplyRollbackTest extends TestCase
{
    use DatabaseTransactions;

    private int $tenantA;

    private int $tenantB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantA = (int) Tenant::query()->create([
            'name' => 'SPEC06 Tenant A',
            'slug' => 'spec06-a-'.Str::random(6),
            'domain' => 'spec06-a-'.Str::random(6).'.test',
            'is_active' => true,
        ])->id;

        $this->tenantB = (int) Tenant::query()->create([
            'name' => 'SPEC06 Tenant B',
            'slug' => 'spec06-b-'.Str::random(6),
            'domain' => 'spec06-b-'.Str::random(6).'.test',
            'is_active' => true,
        ])->id;
    }

    /**
     * @param  list<array<string, mixed>>  $payload
     */
    private function seedBatch(int $tenantId, string $status, array $payload): string
    {
        $batchId = 'BATCH-'.strtoupper(Str::random(8));
        DB::transaction(function () use ($tenantId, $batchId, $status, $payload): void {
            PostgresTenantGuc::set($tenantId);
            ImportBatch::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'batch_id' => $batchId,
                'file_name' => 'mikrotik_import.json',
                'file_path' => 'subscriber-imports/mikrotik_import.json',
                'status' => $status,
                'total_rows' => count($payload),
                'preview_payload' => $payload,
            ]);
        });

        return $batchId;
    }

    public function test_apply_and_rollback_handle_created_and_updated_records_idempotently(): void
    {
        $existingUser = 'spec06_existing_'.Str::random(6);
        $newUser = 'spec06_new_'.Str::random(6);
        $existingSubId = (string) Str::uuid();

        DB::transaction(function () use ($existingSubId, $existingUser): void {
            PostgresTenantGuc::set($this->tenantA);
            DB::table('subscribers')->insert([
                'subscriber_id' => $existingSubId,
                'tenant_id' => $this->tenantA,
                'username' => $existingUser,
                'bandwidth_profile' => '10M/10M',
                'status' => 'active',
                'created_at' => now(),
            ]);
        });

        $batchId = $this->seedBatch($this->tenantA, 'previewed', [
            ['username' => $existingUser, 'bandwidth_profile' => '50M/50M', 'status' => 'active', 'password' => 'Pass@New1'],
            ['username' => $newUser, 'bandwidth_profile' => '20M/20M', 'status' => 'active', 'password' => 'Pass@New2'],
        ]);

        $service = app(ImportApplyRollbackService::class);

        $applied = $service->apply($this->tenantA, $batchId);
        $this->assertFalse($applied['idempotent_replay']);
        $this->assertSame('applied', $applied['status']);
        $this->assertSame(1, $applied['created']);
        $this->assertSame(1, $applied['updated']);
        $this->assertSame(2, $applied['total_items']);

        // Idempotent re-apply
        $reapply = $service->apply($this->tenantA, $batchId);
        $this->assertTrue($reapply['idempotent_replay']);
        $this->assertSame(2, $reapply['total_items']);

        PostgresTenantGuc::set($this->tenantA);
        $this->assertSame('50M/50M', DB::table('subscribers')->where('subscriber_id', $existingSubId)->value('bandwidth_profile'));
        $this->assertTrue(DB::table('subscribers')->where('tenant_id', $this->tenantA)->where('username', $newUser)->exists());

        // Rollback reverts created and restores updated
        $rolledBack = $service->rollback($this->tenantA, $batchId, 'Validation mismatch');
        $this->assertFalse($rolledBack['idempotent_replay']);
        $this->assertSame('rolled_back', $rolledBack['status']);
        $this->assertSame(1, $rolledBack['deleted_created']);
        $this->assertSame(1, $rolledBack['restored_updated']);

        // Idempotent re-rollback
        $reRollback = $service->rollback($this->tenantA, $batchId, 'Duplicate retry');
        $this->assertTrue($reRollback['idempotent_replay']);
        $this->assertSame(1, $reRollback['deleted_created']);
        $this->assertSame(1, $reRollback['restored_updated']);

        PostgresTenantGuc::set($this->tenantA);
        $this->assertSame('10M/10M', DB::table('subscribers')->where('subscriber_id', $existingSubId)->value('bandwidth_profile'));
        $this->assertFalse(DB::table('subscribers')->where('tenant_id', $this->tenantA)->where('username', $newUser)->exists());
    }

    public function test_apply_rejects_conflicts_atomically_with_zero_partial_writes(): void
    {
        $cleanUser = 'spec06_clean_'.Str::random(6);
        $conflictUser = 'spec06_conflict_'.Str::random(6);
        $batchId = $this->seedBatch($this->tenantA, 'validated', [
            ['username' => $cleanUser, 'bandwidth_profile' => '20M/20M', 'status' => 'active'],
            ['username' => $conflictUser, 'bandwidth_profile' => '20M/20M', 'conflicts' => ['already_exists']],
        ]);

        try {
            app(ImportApplyRollbackService::class)->apply($this->tenantA, $batchId);
            $this->fail('Expected InvalidArgumentException on unresolved conflict.');
        } catch (InvalidArgumentException) {
            // Expected
        }

        PostgresTenantGuc::set($this->tenantA);
        $this->assertFalse(DB::table('subscribers')->where('tenant_id', $this->tenantA)->where('username', $cleanUser)->exists());
        $this->assertSame('validated', ImportBatch::withoutGlobalScopes()->where('batch_id', $batchId)->value('status'));
    }

    public function test_cross_tenant_apply_and_rollback_fail_closed(): void
    {
        $batchId = $this->seedBatch($this->tenantB, 'previewed', [
            ['username' => 'tenant_b_user_'.Str::random(6), 'bandwidth_profile' => '20M/20M', 'status' => 'active'],
        ]);

        $service = app(ImportApplyRollbackService::class);

        try {
            $service->apply($this->tenantA, $batchId);
            $this->fail('Expected ModelNotFoundException on cross-tenant apply.');
        } catch (ModelNotFoundException) {
            // Expected
        }

        $service->apply($this->tenantB, $batchId);

        $this->expectException(ModelNotFoundException::class);
        $service->rollback($this->tenantA, $batchId, 'Cross-tenant attempt');
    }

    public function test_invalid_status_transitions_fail_closed(): void
    {
        $service = app(ImportApplyRollbackService::class);

        $pendingBatch = $this->seedBatch($this->tenantA, 'pending', [
            ['username' => 'u_'.Str::random(6), 'bandwidth_profile' => '10M/10M'],
        ]);

        try {
            $service->apply($this->tenantA, $pendingBatch);
            $this->fail('Expected InvalidArgumentException applying pending batch.');
        } catch (InvalidArgumentException) {
            // Expected
        }

        $previewedBatch = $this->seedBatch($this->tenantA, 'previewed', [
            ['username' => 'u_'.Str::random(6), 'bandwidth_profile' => '10M/10M'],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $service->rollback($this->tenantA, $previewedBatch, 'Not yet applied');
    }
}
