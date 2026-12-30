<?php

declare(strict_types=1);

namespace Tests\Feature\Import;

use App\Models\ImportBatch;
use App\Services\Subscriber\ImportApplyRollbackService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

final class Spec06ImportPreviewProducerTest extends TestCase
{
    use DatabaseTransactions;

    private int $tenantA = 9601;

    private int $tenantB = 9602;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('tenants')->insertOrIgnore([
            [
                'id' => $this->tenantA,
                'name' => 'SPEC06 Preview Tenant A',
                'slug' => 'spec06-prev-a-9601',
                'type' => 'reseller',
                'status' => 'active',
            ],
            [
                'id' => $this->tenantB,
                'name' => 'SPEC06 Preview Tenant B',
                'slug' => 'spec06-prev-b-9602',
                'type' => 'reseller',
                'status' => 'active',
            ],
        ]);
    }

    public function test_preview_to_apply_to_rollback_end_to_end_and_redacts_passwords(): void
    {
        $existingUser = '10001';
        $newUser = 'spec06_prev_new_'.Str::random(6);
        $secretPassword = 'PlaintextPreviewSecret@2026!';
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

        $service = app(ImportApplyRollbackService::class);
        $preview = $service->createPreviewBatch($this->tenantA, [
            ['username' => $existingUser, 'bandwidth_profile' => '30M/30M', 'status' => 'active', 'password' => $secretPassword],
            ['username' => $newUser, 'bandwidth_profile' => '20M/20M', 'status' => 'active', 'password' => $secretPassword],
        ], 'mikrotik_export.json');

        $this->assertSame('validated', $preview['status']);
        $this->assertFalse($preview['has_conflicts']);
        $this->assertSame(1, $preview['to_create']);
        $this->assertSame(1, $preview['to_update']);
        $this->assertSame('10001', $preview['rows'][0]['username']);

        // Plaintext password MUST NEVER appear in preview response or persisted preview_payload.
        $previewJson = json_encode($preview, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($secretPassword, $previewJson);
        $this->assertTrue($preview['rows'][0]['password_provided']);

        PostgresTenantGuc::set($this->tenantA);
        $persistedBatch = ImportBatch::withoutGlobalScopes()
            ->where('tenant_id', $this->tenantA)
            ->where('batch_id', $preview['batch_id'])
            ->firstOrFail();
        $this->assertStringNotContainsString($secretPassword, json_encode($persistedBatch->preview_payload, JSON_THROW_ON_ERROR));

        // Apply consumes the persisted validated batch directly.
        $applied = $service->apply($this->tenantA, $preview['batch_id']);
        $this->assertSame('applied', $applied['status']);
        $this->assertSame(1, $applied['created']);
        $this->assertSame(1, $applied['updated']);

        PostgresTenantGuc::set($this->tenantA);
        $this->assertSame('30M/30M', DB::table('subscribers')->where('tenant_id', $this->tenantA)->where('subscriber_id', $existingSubId)->value('bandwidth_profile'));
        $this->assertTrue(DB::table('subscribers')->where('tenant_id', $this->tenantA)->where('username', $newUser)->exists());

        // Rollback reverts created row and restores updated row cleanly.
        $rolledBack = $service->rollback($this->tenantA, $preview['batch_id'], 'Preview e2e rollback');
        $this->assertSame('rolled_back', $rolledBack['status']);
        $this->assertSame(1, $rolledBack['deleted_created']);
        $this->assertSame(1, $rolledBack['restored_updated']);

        PostgresTenantGuc::set($this->tenantA);
        $this->assertSame('10M/10M', DB::table('subscribers')->where('tenant_id', $this->tenantA)->where('subscriber_id', $existingSubId)->value('bandwidth_profile'));
        $this->assertFalse(DB::table('subscribers')->where('tenant_id', $this->tenantA)->where('username', $newUser)->exists());
    }

    public function test_preview_flags_in_payload_duplicates_and_blocks_apply(): void
    {
        $dupUser = 'spec06_dup_'.Str::random(6);
        $service = app(ImportApplyRollbackService::class);

        $preview = $service->createPreviewBatch($this->tenantA, [
            ['username' => $dupUser, 'bandwidth_profile' => '20M/20M'],
            ['username' => $dupUser, 'bandwidth_profile' => '50M/50M'],
        ]);

        $this->assertSame('previewed', $preview['status']);
        $this->assertTrue($preview['has_conflicts']);
        $this->assertSame(1, $preview['duplicate_rows']);

        $this->expectException(InvalidArgumentException::class);
        $service->apply($this->tenantA, $preview['batch_id']);
    }

    public function test_cross_tenant_preview_batch_cannot_be_applied_or_rolled_back(): void
    {
        $service = app(ImportApplyRollbackService::class);
        $previewB = $service->createPreviewBatch($this->tenantB, [
            ['username' => 'tenant_b_prev_'.Str::random(6), 'bandwidth_profile' => '15M/15M'],
        ]);

        try {
            $service->apply($this->tenantA, $previewB['batch_id']);
            $this->fail('Expected ModelNotFoundException on cross-tenant apply.');
        } catch (ModelNotFoundException) {
            // Expected
        }

        $service->apply($this->tenantB, $previewB['batch_id']);

        $this->expectException(ModelNotFoundException::class);
        $service->rollback($this->tenantA, $previewB['batch_id'], 'Cross-tenant attempt');
    }

    public function test_import_preview_apply_and_rollback_route_rbac_middleware(): void
    {
        $routes = collect(app('router')->getRoutes()->getRoutes());

        $previewRoute = $routes->first(
            static fn ($r): bool => str_ends_with($r->uri(), 'subscribers/import/preview') && in_array('POST', $r->methods(), true)
        );
        $this->assertNotNull($previewRoute);
        $this->assertContains('permission:subscribers.create', $previewRoute->gatherMiddleware());

        $applyRoute = $routes->first(
            static fn ($r): bool => str_ends_with($r->uri(), 'subscribers/import/{batchId}/apply')
        );
        $this->assertNotNull($applyRoute);
        $this->assertContains('permission:subscribers.create', $applyRoute->gatherMiddleware());

        $rollbackRoute = $routes->first(
            static fn ($r): bool => str_ends_with($r->uri(), 'subscribers/import/{batchId}/rollback')
        );
        $this->assertNotNull($rollbackRoute);
        $this->assertContains('permission:subscribers.delete', $rollbackRoute->gatherMiddleware());
    }
}
