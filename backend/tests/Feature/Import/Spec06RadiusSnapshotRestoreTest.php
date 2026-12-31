<?php

declare(strict_types=1);

namespace Tests\Feature\Import;

use App\Services\Subscriber\ImportApplyRollbackService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class Spec06RadiusSnapshotRestoreTest extends TestCase
{
    use DatabaseTransactions;

    private int $tenantA = 9901;

    private int $tenantB = 9902;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('tenants')->insertOrIgnore([
            [
                'id' => $this->tenantA,
                'name' => 'SPEC06 Restore Tenant A',
                'slug' => 'spec06-restore-a-9901',
                'type' => 'reseller',
                'status' => 'active',
            ],
            [
                'id' => $this->tenantB,
                'name' => 'SPEC06 Restore Tenant B',
                'slug' => 'spec06-restore-b-9902',
                'type' => 'reseller',
                'status' => 'active',
            ],
        ]);
    }

    public function test_v2_rollback_restores_exact_radius_state_and_decrypts_radcheck_password(): void
    {
        $subId = (string) Str::uuid();
        $username = 'rst_v2_'.Str::random(6);
        $origSecret = 'OrigSecret#'.Str::random(10);
        $newSecret = 'NewSecret#'.Str::random(10);
        $groupId = null;

        DB::transaction(function () use ($subId, $username, $origSecret, &$groupId): void {
            PostgresTenantGuc::set($this->tenantA);

            DB::table('subscribers')->insert([
                'subscriber_id' => $subId,
                'tenant_id' => $this->tenantA,
                'username' => $username,
                'bandwidth_profile' => '15M/15M',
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
                    'value' => $origSecret,
                ],
                [
                    'tenant_id' => $this->tenantA,
                    'subscriber_id' => $subId,
                    'username' => $username,
                    'attribute' => 'Simultaneous-Use',
                    'op' => ':=',
                    'value' => '2',
                ],
            ]);

            DB::table('radreply')->insert([
                [
                    'tenant_id' => $this->tenantA,
                    'subscriber_id' => $subId,
                    'username' => $username,
                    'attribute' => 'Framed-Pool',
                    'op' => ':=',
                    'value' => 'custom_vip_pool',
                ],
                [
                    'tenant_id' => $this->tenantA,
                    'subscriber_id' => $subId,
                    'username' => $username,
                    'attribute' => 'Mikrotik-Rate-Limit',
                    'op' => ':=',
                    'value' => '15M/15M',
                ],
                [
                    'tenant_id' => $this->tenantA,
                    'subscriber_id' => $subId,
                    'username' => $username,
                    'attribute' => 'Session-Timeout',
                    'op' => ':=',
                    'value' => '3600',
                ],
            ]);

            $groupId = DB::table('radusergroup')->insertGetId([
                'username' => $username,
                'groupname' => 'vip_15m',
                'priority' => 3,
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
        $preview = $svc->createPreviewBatch($this->tenantA, [
            ['username' => $username, 'bandwidth_profile' => '50M/50M', 'status' => 'suspended'],
        ]);

        // Pass new password on apply override so radcheck is overwritten.
        $svc->apply($this->tenantA, $preview['batch_id'], [
            ['username' => $username, 'password' => $newSecret, 'bandwidth_profile' => '50M/50M', 'status' => 'suspended'],
        ]);

        // Also mutate radusergroup row to prove rollback restores original groupname/priority.
        DB::table('radusergroup')->where('id', $groupId)->update(['groupname' => 'overwritten_50m', 'priority' => 9]);

        PostgresTenantGuc::set($this->tenantA);
        $item = DB::table('import_batch_items')
            ->where('tenant_id', $this->tenantA)
            ->where('batch_id', $preview['batch_id'])
            ->where('username', $username)
            ->first();
        $this->assertNotNull($item);
        $this->assertSame(2, (int) $item->snapshot_schema_version);

        // Verify password is encrypted at rest inside import_batch_item_radius_snapshots.
        $snapRows = DB::table('import_batch_item_radius_snapshots')
            ->where('tenant_id', $this->tenantA)
            ->where('item_id', (string) $item->id)
            ->get();
        $this->assertCount(7, $snapRows);
        foreach ($snapRows as $snap) {
            $this->assertStringNotContainsString($origSecret, (string) $snap->payload_json);
        }

        // Verify password row decrypts cleanly to original secret.
        $pwSnap = $snapRows->first(function (object $row): bool {
            if ($row->table_name !== 'radcheck') {
                return false;
            }
            /** @var array<string, mixed> $p */
            $p = json_decode((string) $row->payload_json, true);

            return ($p['attribute'] ?? null) === 'Cleartext-Password';
        });
        $this->assertNotNull($pwSnap);
        /** @var array<string, mixed> $pwPayload */
        $pwPayload = json_decode((string) $pwSnap->payload_json, true);
        $this->assertTrue((bool) ($pwPayload['encrypted'] ?? false));
        $this->assertSame($origSecret, Crypt::decryptString((string) $pwPayload['value']));

        // Roll back cleanly.
        $rb = $svc->rollback($this->tenantA, $preview['batch_id'], 'Full v2 restore test');
        $this->assertSame('rolled_back', $rb['status']);
        $this->assertSame(0, $rb['conflicts']);
        $this->assertSame(1, $rb['restored_updated']);

        PostgresTenantGuc::set($this->tenantA);
        $sub = DB::table('subscribers')
            ->where('tenant_id', $this->tenantA)
            ->where('subscriber_id', $subId)
            ->first();
        $this->assertNotNull($sub);
        $this->assertSame('active', (string) $sub->status);
        $this->assertSame('15M/15M', (string) $sub->bandwidth_profile);

        // radcheck restored row-for-row with decrypted original secret.
        $radcheck = DB::table('radcheck')
            ->where('tenant_id', $this->tenantA)
            ->where('subscriber_id', $subId)
            ->pluck('value', 'attribute')
            ->all();
        $this->assertCount(2, $radcheck);
        $this->assertSame($origSecret, $radcheck['Cleartext-Password'] ?? null);
        $this->assertSame('2', $radcheck['Simultaneous-Use'] ?? null);

        // radreply restored row-for-row including custom Session-Timeout.
        $radreply = DB::table('radreply')
            ->where('tenant_id', $this->tenantA)
            ->where('subscriber_id', $subId)
            ->pluck('value', 'attribute')
            ->all();
        $this->assertCount(3, $radreply);
        $this->assertSame('custom_vip_pool', $radreply['Framed-Pool'] ?? null);
        $this->assertSame('15M/15M', $radreply['Mikrotik-Rate-Limit'] ?? null);
        $this->assertSame('3600', $radreply['Session-Timeout'] ?? null);

        // radusergroup restored to original groupname & priority.
        $group = DB::table('radusergroup')->where('id', $groupId)->first();
        $this->assertNotNull($group);
        $this->assertSame('vip_15m', (string) $group->groupname);
        $this->assertSame(3, (int) $group->priority);

        // aaa_user_directory restored to active.
        $dirStatus = DB::table('aaa_user_directory')
            ->where('tenant_id', $this->tenantA)
            ->where('username', $username)
            ->value('status');
        $this->assertSame('active', $dirStatus);
    }

    public function test_created_subscriber_rollback_removes_all_tenant_radius_rows(): void
    {
        $username = 'rst_new_'.Str::random(6);
        $secret = 'InitSecret#'.Str::random(8);

        $svc = app(ImportApplyRollbackService::class);
        $preview = $svc->createPreviewBatch($this->tenantA, [
            ['username' => $username, 'bandwidth_profile' => '25M/25M', 'status' => 'active'],
        ]);
        $svc->apply($this->tenantA, $preview['batch_id'], [
            ['username' => $username, 'password' => $secret, 'bandwidth_profile' => '25M/25M', 'status' => 'active'],
        ]);

        PostgresTenantGuc::set($this->tenantA);
        $this->assertSame(1, DB::table('subscribers')->where('tenant_id', $this->tenantA)->where('username', $username)->count());
        $this->assertGreaterThan(0, DB::table('radcheck')->where('tenant_id', $this->tenantA)->where('username', $username)->count());
        $this->assertGreaterThan(0, DB::table('radreply')->where('tenant_id', $this->tenantA)->where('username', $username)->count());

        $rb = $svc->rollback($this->tenantA, $preview['batch_id'], 'Remove created');
        $this->assertSame('rolled_back', $rb['status']);
        $this->assertSame(1, $rb['deleted_created']);

        PostgresTenantGuc::set($this->tenantA);
        $this->assertSame(0, DB::table('subscribers')->where('tenant_id', $this->tenantA)->where('username', $username)->count());
        $this->assertSame(0, DB::table('radcheck')->where('tenant_id', $this->tenantA)->where('username', $username)->count());
        $this->assertSame(0, DB::table('radreply')->where('tenant_id', $this->tenantA)->where('username', $username)->count());
        $this->assertSame(0, DB::table('aaa_user_directory')->where('tenant_id', $this->tenantA)->where('username', $username)->count());
    }

    public function test_legacy_v1_item_rolls_back_via_legacy_fallback_without_snapshot_rows(): void
    {
        $subId = (string) Str::uuid();
        $username = 'rst_v1_'.Str::random(6);
        $batchId = 'BATCH-V1-'.strtoupper(Str::random(8));

        DB::transaction(function () use ($subId, $username, $batchId): void {
            PostgresTenantGuc::set($this->tenantA);

            DB::table('subscribers')->insert([
                'subscriber_id' => $subId,
                'tenant_id' => $this->tenantA,
                'username' => $username,
                'bandwidth_profile' => '50M/50M',
                'status' => 'suspended',
                'created_at' => now(),
            ]);

            DB::table('radreply')->insert([
                'tenant_id' => $this->tenantA,
                'subscriber_id' => $subId,
                'username' => $username,
                'attribute' => 'Framed-Pool',
                'op' => ':=',
                'value' => 'walled_garden_pool',
            ]);

            DB::table('import_batches')->insert([
                'tenant_id' => $this->tenantA,
                'batch_id' => $batchId,
                'file_name' => 'legacy_v1.json',
                'file_path' => 'subscriber-imports/legacy_v1.json',
                'status' => 'applied',
                'total_rows' => 1,
                'processed_rows' => 1,
                'success_rows' => 1,
                'failed_rows' => 0,
                'duplicate_rows' => 0,
                'applied_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('import_batch_items')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenantA,
                'batch_id' => $batchId,
                'entity_type' => 'subscriber',
                'entity_id' => $subId,
                'username' => $username,
                'action' => 'updated',
                'prior_snapshot' => json_encode([
                    'status' => 'active',
                    'bandwidth_profile' => '10M/10M',
                    'framed_pool' => 'pppoe_active_pool',
                ], JSON_THROW_ON_ERROR),
                'applied_snapshot' => json_encode([
                    'username' => $username,
                    'status' => 'suspended',
                    'bandwidth_profile' => '50M/50M',
                ], JSON_THROW_ON_ERROR),
                'snapshot_schema_version' => 1,
                'radius_synced' => true,
                'rollback_status' => 'applied',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $svc = app(ImportApplyRollbackService::class);
        $rb = $svc->rollback($this->tenantA, $batchId, 'Legacy v1 fallback');
        $this->assertSame('rolled_back', $rb['status']);
        $this->assertSame(1, $rb['restored_updated']);

        PostgresTenantGuc::set($this->tenantA);
        $sub = DB::table('subscribers')
            ->where('tenant_id', $this->tenantA)
            ->where('subscriber_id', $subId)
            ->first();
        $this->assertNotNull($sub);
        $this->assertSame('active', (string) $sub->status);
        $this->assertSame('10M/10M', (string) $sub->bandwidth_profile);

        $pool = DB::table('radreply')
            ->where('tenant_id', $this->tenantA)
            ->where('subscriber_id', $subId)
            ->where('attribute', 'Framed-Pool')
            ->value('value');
        $this->assertSame('pppoe_active_pool', $pool);
    }

    public function test_cross_tenant_identical_username_rollback_never_mutates_other_tenant(): void
    {
        $sharedUsername = 'shared_user_'.Str::random(6);
        $subA = (string) Str::uuid();
        $subB = (string) Str::uuid();
        $secretA = 'TenantASecret#'.Str::random(6);
        $secretB = 'TenantBSecret#'.Str::random(6);
        $groupBId = null;

        DB::transaction(function () use ($subA, $sharedUsername, $secretA): void {
            PostgresTenantGuc::set($this->tenantA);
            DB::table('subscribers')->insert([
                'subscriber_id' => $subA,
                'tenant_id' => $this->tenantA,
                'username' => $sharedUsername,
                'bandwidth_profile' => '10M/10M',
                'status' => 'active',
                'created_at' => now(),
            ]);
            DB::table('radcheck')->insert([
                'tenant_id' => $this->tenantA,
                'subscriber_id' => $subA,
                'username' => $sharedUsername,
                'attribute' => 'Cleartext-Password',
                'op' => ':=',
                'value' => $secretA,
            ]);
            DB::table('radreply')->insert([
                'tenant_id' => $this->tenantA,
                'subscriber_id' => $subA,
                'username' => $sharedUsername,
                'attribute' => 'Framed-Pool',
                'op' => ':=',
                'value' => 'pool_a',
            ]);
            DB::table('aaa_user_directory')->insert([
                'tenant_id' => $this->tenantA,
                'username' => $sharedUsername,
                'subscriber_id' => $subA,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        DB::transaction(function () use ($subB, $sharedUsername, $secretB, &$groupBId): void {
            PostgresTenantGuc::set($this->tenantB);
            DB::table('subscribers')->insert([
                'subscriber_id' => $subB,
                'tenant_id' => $this->tenantB,
                'username' => $sharedUsername,
                'bandwidth_profile' => '100M/100M',
                'status' => 'active',
                'created_at' => now(),
            ]);
            DB::table('radcheck')->insert([
                'tenant_id' => $this->tenantB,
                'subscriber_id' => $subB,
                'username' => $sharedUsername,
                'attribute' => 'Cleartext-Password',
                'op' => ':=',
                'value' => $secretB,
            ]);
            DB::table('radreply')->insert([
                'tenant_id' => $this->tenantB,
                'subscriber_id' => $subB,
                'username' => $sharedUsername,
                'attribute' => 'Framed-Pool',
                'op' => ':=',
                'value' => 'pool_b',
            ]);
            $groupBId = DB::table('radusergroup')->insertGetId([
                'username' => $sharedUsername,
                'groupname' => 'tenant_b_vip',
                'priority' => 1,
            ]);
            DB::table('aaa_user_directory')->insert([
                'tenant_id' => $this->tenantB,
                'username' => $sharedUsername,
                'subscriber_id' => $subB,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $svc = app(ImportApplyRollbackService::class);
        $previewA = $svc->createPreviewBatch($this->tenantA, [
            ['username' => $sharedUsername, 'bandwidth_profile' => '20M/20M', 'status' => 'suspended'],
        ]);
        $svc->apply($this->tenantA, $previewA['batch_id'], [
            ['username' => $sharedUsername, 'password' => 'TempPass#99', 'bandwidth_profile' => '20M/20M', 'status' => 'suspended'],
        ]);

        // Roll back Tenant A.
        $rb = $svc->rollback($this->tenantA, $previewA['batch_id'], 'Tenant A rollback');
        $this->assertSame('rolled_back', $rb['status']);

        // Verify Tenant A restored cleanly.
        PostgresTenantGuc::set($this->tenantA);
        $this->assertSame($secretA, DB::table('radcheck')->where('tenant_id', $this->tenantA)->where('subscriber_id', $subA)->where('attribute', 'Cleartext-Password')->value('value'));
        $this->assertSame('pool_a', DB::table('radreply')->where('tenant_id', $this->tenantA)->where('subscriber_id', $subA)->where('attribute', 'Framed-Pool')->value('value'));

        // Verify Tenant B is 100% untouched.
        PostgresTenantGuc::set($this->tenantB);
        $this->assertSame('100M/100M', DB::table('subscribers')->where('tenant_id', $this->tenantB)->where('subscriber_id', $subB)->value('bandwidth_profile'));
        $this->assertSame($secretB, DB::table('radcheck')->where('tenant_id', $this->tenantB)->where('subscriber_id', $subB)->where('attribute', 'Cleartext-Password')->value('value'));
        $this->assertSame('pool_b', DB::table('radreply')->where('tenant_id', $this->tenantB)->where('subscriber_id', $subB)->where('attribute', 'Framed-Pool')->value('value'));
        $this->assertSame('active', DB::table('aaa_user_directory')->where('tenant_id', $this->tenantB)->where('username', $sharedUsername)->value('status'));
        $this->assertSame('tenant_b_vip', DB::table('radusergroup')->where('id', $groupBId)->value('groupname'));
    }

    public function test_conflict_guard_blocks_radius_restore_until_force_true(): void
    {
        $subId = (string) Str::uuid();
        $username = 'rst_cf_'.Str::random(6);
        $origSecret = 'CfOrig#'.Str::random(8);

        DB::transaction(function () use ($subId, $username, $origSecret): void {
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
                'tenant_id' => $this->tenantA,
                'subscriber_id' => $subId,
                'username' => $username,
                'attribute' => 'Cleartext-Password',
                'op' => ':=',
                'value' => $origSecret,
            ]);
            DB::table('radreply')->insert([
                'tenant_id' => $this->tenantA,
                'subscriber_id' => $subId,
                'username' => $username,
                'attribute' => 'Framed-Pool',
                'op' => ':=',
                'value' => 'orig_pool',
            ]);
        });

        $svc = app(ImportApplyRollbackService::class);
        $preview = $svc->createPreviewBatch($this->tenantA, [
            ['username' => $username, 'bandwidth_profile' => '30M/30M', 'status' => 'suspended'],
        ]);
        $svc->apply($this->tenantA, $preview['batch_id'], [
            ['username' => $username, 'password' => 'AppliedPass#1', 'bandwidth_profile' => '30M/30M', 'status' => 'suspended'],
        ]);

        // Introduce post-apply manual drift.
        DB::transaction(function () use ($subId): void {
            PostgresTenantGuc::set($this->tenantA);
            DB::table('subscribers')
                ->where('tenant_id', $this->tenantA)
                ->where('subscriber_id', $subId)
                ->update(['bandwidth_profile' => '99M/99M']);
        });

        // Default rollback (force=false) must fail closed without restoring RADIUS.
        $conflict = $svc->rollback($this->tenantA, $preview['batch_id'], 'Conflict expected', false);
        $this->assertSame('conflict', $conflict['status']);
        $this->assertSame(1, $conflict['conflicts']);

        PostgresTenantGuc::set($this->tenantA);
        $this->assertSame('99M/99M', DB::table('subscribers')->where('tenant_id', $this->tenantA)->where('subscriber_id', $subId)->value('bandwidth_profile'));
        $this->assertSame('walled_garden_pool', DB::table('radreply')->where('tenant_id', $this->tenantA)->where('subscriber_id', $subId)->where('attribute', 'Framed-Pool')->value('value'));

        // Explicit force=true performs full v2 RADIUS restore.
        $forced = $svc->rollback($this->tenantA, $preview['batch_id'], 'Forced restore', true);
        $this->assertSame('rolled_back', $forced['status']);
        $this->assertSame(0, $forced['conflicts']);

        PostgresTenantGuc::set($this->tenantA);
        $this->assertSame('10M/10M', DB::table('subscribers')->where('tenant_id', $this->tenantA)->where('subscriber_id', $subId)->value('bandwidth_profile'));
        $this->assertSame('orig_pool', DB::table('radreply')->where('tenant_id', $this->tenantA)->where('subscriber_id', $subId)->where('attribute', 'Framed-Pool')->value('value'));
        $this->assertSame($origSecret, DB::table('radcheck')->where('tenant_id', $this->tenantA)->where('subscriber_id', $subId)->where('attribute', 'Cleartext-Password')->value('value'));
    }

    public function test_corrupted_encrypted_snapshot_aborts_rollback_atomically(): void
    {
        $subId = (string) Str::uuid();
        $username = 'rst_bad_'.Str::random(6);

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
            DB::table('radcheck')->insert([
                'tenant_id' => $this->tenantA,
                'subscriber_id' => $subId,
                'username' => $username,
                'attribute' => 'Cleartext-Password',
                'op' => ':=',
                'value' => 'GoodSecret#1',
            ]);
        });

        $svc = app(ImportApplyRollbackService::class);
        $preview = $svc->createPreviewBatch($this->tenantA, [
            ['username' => $username, 'bandwidth_profile' => '40M/40M', 'status' => 'active'],
        ]);
        $svc->apply($this->tenantA, $preview['batch_id']);

        // Corrupt the encrypted snapshot payload.
        DB::transaction(function () use ($preview): void {
            PostgresTenantGuc::set($this->tenantA);
            $itemId = (string) DB::table('import_batch_items')
                ->where('tenant_id', $this->tenantA)
                ->where('batch_id', $preview['batch_id'])
                ->value('id');

            DB::table('import_batch_item_radius_snapshots')
                ->where('tenant_id', $this->tenantA)
                ->where('item_id', $itemId)
                ->where('table_name', 'radcheck')
                ->update([
                    'payload_json' => json_encode([
                        'subscriber_id' => 'invalid',
                        'username' => 'corrupted',
                        'attribute' => 'Cleartext-Password',
                        'op' => ':=',
                        'value' => 'NOT_A_VALID_LARAVEL_CIPHERTEXT',
                        'encrypted' => true,
                    ], JSON_THROW_ON_ERROR),
                ]);
        });

        $threw = false;
        try {
            $svc->rollback($this->tenantA, $preview['batch_id'], 'Should fail atomically');
        } catch (RuntimeException $e) {
            $threw = true;
            $this->assertStringNotContainsString('GoodSecret#1', $e->getMessage());
            $this->assertStringNotContainsString('NOT_A_VALID_LARAVEL_CIPHERTEXT', $e->getMessage());
        }
        $this->assertTrue($threw, 'Expected RuntimeException on corrupted snapshot decryption.');

        // Batch and subscriber must remain in applied state after atomic rollback.
        PostgresTenantGuc::set($this->tenantA);
        $this->assertSame('applied', DB::table('import_batches')->where('tenant_id', $this->tenantA)->where('batch_id', $preview['batch_id'])->value('status'));
        $this->assertSame('40M/40M', DB::table('subscribers')->where('tenant_id', $this->tenantA)->where('subscriber_id', $subId)->value('bandwidth_profile'));
    }
}
