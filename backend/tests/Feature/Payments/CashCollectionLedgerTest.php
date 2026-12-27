<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\CashCollection;
use App\Models\User;
use App\Services\Tenant\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class CashCollectionLedgerTest extends TestCase
{
    private const TABLE = 'cash_collections';

    private const RLS_ROLE = 'isp_cash_rls_verify_role';

    /** @var list<string> */
    private array $createdCollectionIds = [];

    private function runMigration(): void
    {
        $migration = require database_path('migrations/2026_12_26_000002_upgrade_cash_collections_for_field_ledger.php');
        $migration->up();
    }

    protected function tearDown(): void
    {
        Auth::logout();

        $tenantContext = app(TenantContext::class);
        $tenantContext->setSuperAdmin(true);
        $tenantContext->setTenantId(null);

        if ($this->createdCollectionIds !== []) {
            DB::statement("SELECT set_config('app.is_super_admin', 'true', false)");
            DB::table(self::TABLE)->whereIn('collection_id', $this->createdCollectionIds)->delete();
            DB::statement("SELECT set_config('app.is_super_admin', 'false', false)");
            $this->createdCollectionIds = [];
        }

        $tenantContext->setSuperAdmin(false);

        parent::tearDown();
    }

    public function test_cash_collections_schema_indexes_and_rls_policy(): void
    {
        $this->runMigration();

        $this->assertTrue(Schema::hasTable(self::TABLE));
        $this->assertTrue(Schema::hasColumns(self::TABLE, [
            'id',
            'collection_id',
            'tenant_id',
            'shift_id',
            'collector_id',
            'subscriber_id',
            'invoice_id',
            'zone_id',
            'amount_bdt',
            'status',
            'receipt_number',
            'collected_at',
            'verified_by',
            'verified_at',
            'deposited_at',
            'notes',
            'created_at',
            'updated_at',
        ]));

        $indexes = Schema::getIndexes(self::TABLE);

        $tenantReceiptUnique = collect($indexes)->first(
            fn (array $idx): bool => ($idx['unique'] ?? false) === true
                && ($idx['columns'] ?? []) === ['tenant_id', 'receipt_number']
        );
        $globalReceiptUnique = collect($indexes)->first(
            fn (array $idx): bool => ($idx['unique'] ?? false) === true
                && ($idx['columns'] ?? []) === ['receipt_number']
        );
        $collectorStatusIndex = collect($indexes)->first(
            fn (array $idx): bool => ($idx['columns'] ?? []) === ['tenant_id', 'collector_id', 'status']
        );
        $zoneStatusIndex = collect($indexes)->first(
            fn (array $idx): bool => ($idx['columns'] ?? []) === ['tenant_id', 'zone_id', 'status']
        );
        $collectedAtIndex = collect($indexes)->first(
            fn (array $idx): bool => ($idx['columns'] ?? []) === ['tenant_id', 'collected_at']
        );

        $this->assertNotNull($tenantReceiptUnique, 'Missing unique (tenant_id, receipt_number) index');
        $this->assertNull($globalReceiptUnique, 'Global unique receipt_number index must be removed');
        $this->assertNotNull($collectorStatusIndex, 'Missing (tenant_id, collector_id, status) index');
        $this->assertNotNull($zoneStatusIndex, 'Missing (tenant_id, zone_id, status) index');
        $this->assertNotNull($collectedAtIndex, 'Missing (tenant_id, collected_at) index');

        if (DB::connection()->getDriverName() === 'pgsql') {
            $rls = DB::selectOne(
                'SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = ?::regclass',
                ['public.'.self::TABLE]
            );
            $this->assertNotNull($rls);
            $this->assertTrue((bool) $rls->relrowsecurity, 'RLS must be ENABLED on cash_collections');
            $this->assertTrue((bool) $rls->relforcerowsecurity, 'RLS must be FORCED on cash_collections');

            $policy = DB::selectOne(
                'SELECT policyname, cmd FROM pg_policies WHERE schemaname = ? AND tablename = ? AND policyname = ?',
                ['public', self::TABLE, 'tenant_rls']
            );
            $this->assertNotNull($policy, 'Missing tenant_rls policy on cash_collections');
            $this->assertSame('ALL', $policy->cmd);

            $shiftCol = DB::selectOne(
                "SELECT is_nullable FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ? AND column_name = 'shift_id'",
                [self::TABLE]
            );
            $this->assertSame('YES', $shiftCol?->is_nullable, 'shift_id must be nullable for field collections');
        }
    }

    public function test_model_casts_decimal_string_guards_mass_assignment_and_scopes_tenant(): void
    {
        $this->runMigration();

        $tenantContext = app(TenantContext::class);
        $tenantA = 900201;
        $tenantB = 900202;
        $collectionId = (string) Str::uuid();
        $receipt = 'RCP-MODEL-'.strtoupper(Str::random(8));

        $tenantContext->setSuperAdmin(false);
        $tenantContext->setTenantId($tenantA);

        $collection = CashCollection::query()->create([
            'collection_id' => $collectionId,
            'collector_id' => 42,
            'subscriber_id' => (string) Str::uuid(),
            'invoice_id' => null,
            'zone_id' => 7,
            'receipt_number' => $receipt,
            'amount_bdt' => '1500.50',
            'collected_at' => now(),
            'notes' => 'Field collection advance',
            // Attempted mass-assignment of protected workflow/audit columns must be ignored.
            'status' => CashCollection::STATUS_DEPOSITED,
            'verified_by' => 999,
            'verified_at' => now(),
            'deposited_at' => now(),
        ]);
        $this->createdCollectionIds[] = $collectionId;

        $fresh = CashCollection::query()->findOrFail($collectionId);

        $this->assertSame($tenantA, $fresh->tenant_id);
        $this->assertSame('1500.50', $fresh->amount_bdt);
        $this->assertIsString($fresh->amount_bdt);
        $this->assertSame(CashCollection::STATUS_PENDING, $fresh->status);
        $this->assertNull($fresh->verified_by);
        $this->assertNull($fresh->verified_at);
        $this->assertNull($fresh->deposited_at);
        $this->assertNotNull($fresh->created_at);
        $this->assertNotNull($fresh->updated_at);

        // TenantScope blocks cross-tenant reads.
        $tenantContext->setTenantId($tenantB);
        $this->assertNull(CashCollection::query()->find($collectionId));

        // BelongsToTenant blocks cross-tenant tenant_id spoof by authenticated non-SuperAdmin.
        $fakeUser = new User;
        $fakeUser->forceFill(['id' => 1001, 'tenant_id' => $tenantB, 'role' => 'collector']);
        Auth::setUser($fakeUser);

        $this->expectException(AuthorizationException::class);
        CashCollection::query()->create([
            'collection_id' => (string) Str::uuid(),
            'tenant_id' => $tenantA,
            'subscriber_id' => (string) Str::uuid(),
            'receipt_number' => 'RCP-SPOOF-'.strtoupper(Str::random(8)),
            'amount_bdt' => '500.00',
        ]);
    }

    public function test_unique_receipt_number_is_scoped_by_tenant_id(): void
    {
        $this->runMigration();

        $tenantContext = app(TenantContext::class);
        $tenantA = 900211;
        $tenantB = 900212;
        $sharedReceipt = 'RCP-SHARED-'.strtoupper(Str::random(8));

        $idA = (string) Str::uuid();
        $idB = (string) Str::uuid();
        $idDup = (string) Str::uuid();

        $tenantContext->setSuperAdmin(false);
        $tenantContext->setTenantId($tenantA);
        CashCollection::query()->create([
            'collection_id' => $idA,
            'collector_id' => 10,
            'subscriber_id' => (string) Str::uuid(),
            'receipt_number' => $sharedReceipt,
            'amount_bdt' => '1000.00',
        ]);
        $this->createdCollectionIds[] = $idA;

        // Same receipt number under a different tenant MUST succeed.
        $tenantContext->setTenantId($tenantB);
        CashCollection::query()->create([
            'collection_id' => $idB,
            'collector_id' => 20,
            'subscriber_id' => (string) Str::uuid(),
            'receipt_number' => $sharedReceipt,
            'amount_bdt' => '1200.00',
        ]);
        $this->createdCollectionIds[] = $idB;

        $this->assertSame(1, CashCollection::query()->where('receipt_number', $sharedReceipt)->count());

        // Duplicate receipt number within the same tenant MUST fail.
        // Wrap in a savepoint so PostgreSQL does not leave the outer test
        // transaction in an aborted (25P02) state during tearDown().
        $caught = false;
        try {
            DB::transaction(function () use ($idDup, $sharedReceipt): void {
                CashCollection::query()->create([
                    'collection_id' => $idDup,
                    'collector_id' => 20,
                    'subscriber_id' => (string) Str::uuid(),
                    'receipt_number' => $sharedReceipt,
                    'amount_bdt' => '800.00',
                ]);
            });
        } catch (QueryException) {
            $caught = true;
        }

        $this->assertTrue($caught, 'Expected duplicate receipt number within the same tenant to fail.');
    }

    public function test_postgres_rls_blocks_cross_tenant_read_and_insert_under_non_superuser_role(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL RLS test requires pgsql driver.');
        }

        $this->runMigration();

        $currentRole = DB::selectOne('SELECT rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user');
        $useProbeRole = (bool) (($currentRole->rolsuper ?? false) || ($currentRole->rolbypassrls ?? false));

        if ($useProbeRole) {
            $canCreateRole = (bool) (DB::selectOne('SELECT rolcreaterole FROM pg_roles WHERE rolname = current_user')->rolcreaterole ?? false);
            if (! $canCreateRole) {
                $this->markTestSkipped('Current DB role bypasses RLS and cannot create a NOSUPERUSER test role.');
            }
        }

        $tenantA = 900221;
        $tenantB = 900222;
        $idA = (string) Str::uuid();
        $idB = (string) Str::uuid();
        $idAllowed = (string) Str::uuid();
        $idBlocked = (string) Str::uuid();
        $idNoGuc = (string) Str::uuid();

        $this->createdCollectionIds[] = $idA;
        $this->createdCollectionIds[] = $idB;
        $this->createdCollectionIds[] = $idAllowed;
        $this->createdCollectionIds[] = $idBlocked;
        $this->createdCollectionIds[] = $idNoGuc;

        if ($useProbeRole) {
            $exists = DB::selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [self::RLS_ROLE]);
            if ($exists === null) {
                DB::statement('CREATE ROLE '.self::RLS_ROLE.' NOSUPERUSER NOBYPASSRLS NOINHERIT');
            }
            DB::statement('GRANT '.self::RLS_ROLE.' TO current_user');
            DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON '.self::TABLE.' TO '.self::RLS_ROLE);
            DB::statement('GRANT USAGE, SELECT ON SEQUENCE '.self::TABLE.'_id_seq TO '.self::RLS_ROLE);
        }

        // Seed rows for tenant A and tenant B.
        DB::statement("SELECT set_config('app.is_super_admin', 'true', false)");
        DB::table(self::TABLE)->insert([
            [
                'collection_id' => $idA,
                'tenant_id' => $tenantA,
                'collector_id' => 11,
                'subscriber_id' => (string) Str::uuid(),
                'receipt_number' => 'RCP-RLS-A-'.strtoupper(Str::random(6)),
                'amount_bdt' => '750.00',
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'collection_id' => $idB,
                'tenant_id' => $tenantB,
                'collector_id' => 22,
                'subscriber_id' => (string) Str::uuid(),
                'receipt_number' => 'RCP-RLS-B-'.strtoupper(Str::random(6)),
                'amount_bdt' => '950.00',
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::statement("SELECT set_config('app.is_super_admin', 'false', false)");

        DB::beginTransaction();
        try {
            if ($useProbeRole) {
                DB::statement('SET LOCAL ROLE '.self::RLS_ROLE);
            }

            // 1. Fail-closed with no tenant GUC set: zero rows visible.
            DB::statement("SELECT set_config('app.is_super_admin', 'false', true)");
            DB::statement("SELECT set_config('app.current_tenant_id', '', true)");
            $noGucRows = DB::table(self::TABLE)->whereIn('collection_id', [$idA, $idB])->get();
            $this->assertCount(0, $noGucRows, 'Fail-closed RLS must hide all rows when tenant GUC is unset');

            // 2. Scoped to tenant A: sees only tenant A row.
            DB::statement("SELECT set_config('app.current_tenant_id', ?, true)", [(string) $tenantA]);
            $tenantARows = DB::table(self::TABLE)->whereIn('collection_id', [$idA, $idB])->pluck('collection_id')->all();
            $this->assertSame([$idA], $tenantARows, 'Tenant A role must see only Tenant A rows');

            // 3. Same-tenant insert succeeds.
            DB::table(self::TABLE)->insert([
                'collection_id' => $idAllowed,
                'tenant_id' => $tenantA,
                'collector_id' => 11,
                'subscriber_id' => (string) Str::uuid(),
                'receipt_number' => 'RCP-RLS-OK-'.strtoupper(Str::random(6)),
                'amount_bdt' => '300.00',
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // 4. Cross-tenant insert (tenant B while scoped to tenant A) MUST fail with RLS violation.
            $crossTenantBlocked = false;
            try {
                DB::statement('SAVEPOINT sp_cross_tenant');
                DB::table(self::TABLE)->insert([
                    'collection_id' => $idBlocked,
                    'tenant_id' => $tenantB,
                    'collector_id' => 22,
                    'subscriber_id' => (string) Str::uuid(),
                    'receipt_number' => 'RCP-RLS-X-'.strtoupper(Str::random(6)),
                    'amount_bdt' => '400.00',
                    'status' => 'pending',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::statement('RELEASE SAVEPOINT sp_cross_tenant');
            } catch (QueryException $e) {
                DB::statement('ROLLBACK TO SAVEPOINT sp_cross_tenant');
                $crossTenantBlocked = str_contains(strtolower($e->getMessage()), 'row-level security');
            }
            $this->assertTrue($crossTenantBlocked, 'Cross-tenant insert must be rejected by RLS policy');

            // 5. Insert with no tenant GUC set MUST fail with RLS violation.
            DB::statement("SELECT set_config('app.current_tenant_id', '', true)");
            $noGucInsertBlocked = false;
            try {
                DB::statement('SAVEPOINT sp_no_guc');
                DB::table(self::TABLE)->insert([
                    'collection_id' => $idNoGuc,
                    'tenant_id' => $tenantA,
                    'collector_id' => 11,
                    'subscriber_id' => (string) Str::uuid(),
                    'receipt_number' => 'RCP-RLS-NOGUC-'.strtoupper(Str::random(6)),
                    'amount_bdt' => '200.00',
                    'status' => 'pending',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::statement('RELEASE SAVEPOINT sp_no_guc');
            } catch (QueryException $e) {
                DB::statement('ROLLBACK TO SAVEPOINT sp_no_guc');
                $noGucInsertBlocked = str_contains(strtolower($e->getMessage()), 'row-level security');
            }
            $this->assertTrue($noGucInsertBlocked, 'Insert with unset tenant GUC must be rejected by fail-closed RLS');
        } finally {
            DB::rollBack();
        }
    }
}
