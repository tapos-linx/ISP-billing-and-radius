<?php

declare(strict_types=1);

namespace Tests\Feature\Import;

use App\Models\ImportBatchItem;
use App\Models\ImportBatchItemRadiusSnapshot;
use App\Services\Subscriber\ImportApplyRollbackService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class Spec06RadiusSnapshotCaptureTest extends TestCase
{
    use DatabaseTransactions;

    private int $tenantA = 9801;

    private int $tenantB = 9802;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('tenants')->insertOrIgnore([
            [
                'id' => $this->tenantA,
                'name' => 'SPEC06 Snapshot Tenant A',
                'slug' => 'spec06-snapshot-a-9801',
                'type' => 'reseller',
                'status' => 'active',
            ],
            [
                'id' => $this->tenantB,
                'name' => 'SPEC06 Snapshot Tenant B',
                'slug' => 'spec06-snapshot-b-9802',
                'type' => 'reseller',
                'status' => 'active',
            ],
        ]);
    }

    public function test_migration_up_down_reup_and_citus_colocation_and_force_rls(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL / Citus.');
        }

        $isOwner = (bool) DB::scalar(
            "SELECT pg_get_userbyid(relowner) = current_user
             FROM pg_class
             WHERE relnamespace = 'public'::regnamespace
               AND relname = 'import_batch_item_radius_snapshots'"
        );

        if ($isOwner) {
            /** @var Migration $migration */
            $migration = require database_path('migrations/2026_12_31_000002_add_radius_snapshot_tables_for_import_batches.php');

            $migration->down();
            $this->assertFalse(Schema::hasTable('import_batch_item_radius_snapshots'));
            $this->assertFalse(Schema::hasColumn('import_batch_items', 'snapshot_schema_version'));

            $migration->up();
        }

        $this->assertTrue(Schema::hasTable('import_batch_item_radius_snapshots'));
        $this->assertTrue(Schema::hasColumn('import_batch_items', 'snapshot_schema_version'));

        $rls = DB::selectOne(
            "SELECT relrowsecurity, relforcerowsecurity
             FROM pg_class
             WHERE relnamespace = 'public'::regnamespace
               AND relname = 'import_batch_item_radius_snapshots'"
        );
        $this->assertNotNull($rls);
        $this->assertTrue((bool) $rls->relrowsecurity);
        $this->assertTrue((bool) $rls->relforcerowsecurity);

        $hasCitus = (bool) DB::scalar("SELECT EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'citus')");
        if ($hasCitus) {
            $coloc = DB::selectOne(
                "SELECT p.colocationid AS parent_coloc, c.colocationid AS child_coloc
                 FROM pg_dist_partition p
                 JOIN pg_dist_partition c ON c.logicalrelid = 'public.import_batch_item_radius_snapshots'::regclass
                 WHERE p.logicalrelid = 'public.import_batch_items'::regclass"
            );
            $this->assertNotNull($coloc);
            $this->assertSame((int) $coloc->parent_coloc, (int) $coloc->child_coloc);
        }
    }

    public function test_apply_captures_full_radius_snapshot_with_encrypted_password_and_schema_version_2(): void
    {
        $subId = (string) Str::uuid();
        $username = 'snap_user_'.Str::random(6);
        $plainSecret = 'SuperSecret#'.Str::random(10);

        DB::transaction(function () use ($subId, $username, $plainSecret): void {
            PostgresTenantGuc::set($this->tenantA);

            DB::table('subscribers')->insert([
                'subscriber_id' => $subId,
                'tenant_id' => $this->tenantA,
                'username' => $username,
                'bandwidth_profile' => '10M/10M',
                'status' => 'active',
                'created_at' => now(),
            ]);

            DB::table('radcheck')->insert([
                [
                    'tenant_id' => $this->tenantA,
                    'subscriber_id' => $subId,
                    'username' => $username,
                    'attribute' => 'Cleartext-Password',
                    'op' => ':=',
                    'value' => $plainSecret,
                ],
                [
                    'tenant_id' => $this->tenantA,
                    'subscriber_id' => $subId,
                    'username' => $username,
                    'attribute' => 'Simultaneous-Use',
                    'op' => ':=',
                    'value' => '1',
                ],
            ]);

            DB::table('radreply')->insert([
                [
                    'tenant_id' => $this->tenantA,
                    'subscriber_id' => $subId,
                    'username' => $username,
                    'attribute' => 'Framed-Pool',
                    'op' => ':=',
                    'value' => 'pppoe_active_pool',
                ],
                [
                    'tenant_id' => $this->tenantA,
                    'subscriber_id' => $subId,
                    'username' => $username,
                    'attribute' => 'Mikrotik-Rate-Limit',
                    'op' => ':=',
                    'value' => '10M/10M',
                ],
            ]);

            DB::table('radusergroup')->insert([
                'username' => $username,
                'groupname' => 'pkg_10m',
                'priority' => 1,
            ]);

            DB::table('aaa_user_directory')->insert([
                'tenant_id' => $this->tenantA,
                'username' => $username,
                'subscriber_id' => $subId,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $svc = app(ImportApplyRollbackService::class);
        $newUsername = 'snap_new_'.Str::random(6);
        $preview = $svc->createPreviewBatch($this->tenantA, [
            ['username' => $username, 'bandwidth_profile' => '50M/50M', 'status' => 'suspended'],
            ['username' => $newUsername, 'bandwidth_profile' => '20M/20M', 'status' => 'active'],
        ]);

        $svc->apply($this->tenantA, $preview['batch_id']);

        PostgresTenantGuc::set($this->tenantA);
        $updatedItem = DB::table('import_batch_items')
            ->where('tenant_id', $this->tenantA)
            ->where('batch_id', $preview['batch_id'])
            ->where('username', $username)
            ->first();
        $createdItem = DB::table('import_batch_items')
            ->where('tenant_id', $this->tenantA)
            ->where('batch_id', $preview['batch_id'])
            ->where('username', $newUsername)
            ->first();

        $this->assertNotNull($updatedItem);
        $this->assertSame(2, (int) $updatedItem->snapshot_schema_version);
        $this->assertNotNull($createdItem);
        $this->assertSame(1, (int) $createdItem->snapshot_schema_version);

        $snapshots = DB::table('import_batch_item_radius_snapshots')
            ->where('tenant_id', $this->tenantA)
            ->where('item_id', (string) $updatedItem->id)
            ->get();

        // Expect 2 radcheck + 2 radreply + 1 radusergroup + 1 aaa_user_directory = 6 rows.
        $this->assertCount(6, $snapshots);

        // Ensure raw plaintext password never appears anywhere in stored payload_json.
        foreach ($snapshots as $row) {
            $rawJson = (string) $row->payload_json;
            $this->assertStringNotContainsString($plainSecret, $rawJson);
        }

        // Verify radcheck Cleartext-Password row is encrypted and round-trips via Crypt.
        $pwRow = $snapshots->first(function (object $row): bool {
            if ($row->table_name !== 'radcheck') {
                return false;
            }
            /** @var array<string, mixed> $payload */
            $payload = json_decode((string) $row->payload_json, true);

            return ($payload['attribute'] ?? null) === 'Cleartext-Password';
        });
        $this->assertNotNull($pwRow);
        /** @var array<string, mixed> $pwPayload */
        $pwPayload = json_decode((string) $pwRow->payload_json, true);
        $this->assertTrue((bool) ($pwPayload['encrypted'] ?? false));
        $this->assertNotSame($plainSecret, $pwPayload['value']);
        $this->assertSame($plainSecret, Crypt::decryptString((string) $pwPayload['value']));

        // Verify radreply captured Framed-Pool and Mikrotik-Rate-Limit prior values.
        $replyAttrs = $snapshots->where('table_name', 'radreply')->mapWithKeys(function (object $row): array {
            /** @var array<string, mixed> $payload */
            $payload = json_decode((string) $row->payload_json, true);

            return [(string) $payload['attribute'] => (string) $payload['value']];
        })->all();
        $this->assertSame('pppoe_active_pool', $replyAttrs['Framed-Pool'] ?? null);
        $this->assertSame('10M/10M', $replyAttrs['Mikrotik-Rate-Limit'] ?? null);

        // Verify radusergroup captured group membership.
        $groupRow = $snapshots->firstWhere('table_name', 'radusergroup');
        $this->assertNotNull($groupRow);
        /** @var array<string, mixed> $groupPayload */
        $groupPayload = json_decode((string) $groupRow->payload_json, true);
        $this->assertSame('pkg_10m', $groupPayload['groupname'] ?? null);

        // Verify aaa_user_directory captured prior status.
        $dirRow = $snapshots->firstWhere('table_name', 'aaa_user_directory');
        $this->assertNotNull($dirRow);
        /** @var array<string, mixed> $dirPayload */
        $dirPayload = json_decode((string) $dirRow->payload_json, true);
        $this->assertSame('active', $dirPayload['status'] ?? null);

        // Verify ImportBatchItem model exposes snapshot_schema_version cast to int.
        $ctx = app(TenantContext::class);
        $ctx->setTenantId($this->tenantA);
        try {
            $modelItem = ImportBatchItem::query()->where('id', (string) $updatedItem->id)->first();
            $this->assertNotNull($modelItem);
            $this->assertSame(2, $modelItem->snapshot_schema_version);
        } finally {
            $ctx->reset();
        }
    }

    public function test_cross_tenant_isolation_under_force_rls_and_tenant_scope(): void
    {
        $subIdA = (string) Str::uuid();
        $subIdB = (string) Str::uuid();
        $itemIdA = (string) Str::uuid();
        $itemIdB = (string) Str::uuid();

        DB::transaction(function () use ($subIdA, $itemIdA): void {
            PostgresTenantGuc::set($this->tenantA);
            DB::table('import_batch_item_radius_snapshots')->insert([
                'tenant_id' => $this->tenantA,
                'item_id' => $itemIdA,
                'table_name' => 'aaa_user_directory',
                'row_key' => 'user_a_'.$subIdA,
                'payload_json' => json_encode(['status' => 'active'], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        });

        DB::transaction(function () use ($subIdB, $itemIdB): void {
            PostgresTenantGuc::set($this->tenantB);
            DB::table('import_batch_item_radius_snapshots')->insert([
                'tenant_id' => $this->tenantB,
                'item_id' => $itemIdB,
                'table_name' => 'aaa_user_directory',
                'row_key' => 'user_b_'.$subIdB,
                'payload_json' => json_encode(['status' => 'suspended'], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        });

        // Under Tenant A RLS + TenantScope, Tenant B row is completely invisible.
        $ctx = app(TenantContext::class);
        $ctx->setTenantId($this->tenantA);
        try {
            PostgresTenantGuc::set($this->tenantA);
            $this->assertSame(1, ImportBatchItemRadiusSnapshot::query()->where('item_id', $itemIdA)->count());
            $this->assertSame(0, ImportBatchItemRadiusSnapshot::query()->where('item_id', $itemIdB)->count());
            // Also verify raw query builder is blocked directly by PostgreSQL FORCE RLS.
            $this->assertSame(0, DB::table('import_batch_item_radius_snapshots')->where('item_id', $itemIdB)->count());
        } finally {
            $ctx->reset();
        }

        // Fail-closed: with cleared TenantContext, TenantScope returns zero rows.
        PostgresTenantGuc::set($this->tenantB);
        $this->assertSame(0, ImportBatchItemRadiusSnapshot::query()->whereIn('item_id', [$itemIdA, $itemIdB])->count());
    }
}
