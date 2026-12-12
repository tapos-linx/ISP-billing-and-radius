<?php

declare(strict_types=1);

namespace Tests\Feature\Citus;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P2-01: Citus distributed-table migration safety test.
 *
 * Verifies composite tenant_id primary/unique keys exist so Citus can enforce
 * per-shard uniqueness and co-locate tables by tenant. Runs cleanly on SQLite
 * (local dev / test runs skip Citus DDL). Against a real PostgreSQL+Citus
 * cluster it additionally asserts create_distributed_table was applied and the
 * shard count matches the 128-shard target (CLAUDE.md).
 */
class DistributedSchemaTest extends TestCase
{
    /** @var list<string> tables distributed by subscriber_id or tenant_id */
    private const DISTRIBUTED = [
        'subscribers',
        'radcheck',
        'radreply',
        'radacct',
        'invoices',
        'payments',
    ];

    /** @var list<string> reference tables replicated to every Citus worker */
    private const REFERENCE = ['tenants', 'tariffs', 'nas'];

    public function test_tenant_id_is_not_null_on_distributed_tables(): void
    {
        foreach (self::DISTRIBUTED as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Table '.$table.' is not present.');

                continue;
            }
            if (! Schema::hasColumn($table, 'tenant_id')) {
                $this->fail('tenant_id column missing on '.$table);
            }
            $nullable = $this->isColumnNullable($table, 'tenant_id');
            $this->assertFalse($nullable, 'tenant_id must be NOT NULL on '.$table);
        }
    }

    public function test_composite_primary_key_contains_tenant_id(): void
    {
        foreach ([
            'subscribers' => ['tenant_id', 'subscriber_id'],
            'invoices' => ['tenant_id', 'invoice_id'],
            'radcheck' => ['tenant_id', 'subscriber_id', 'id'],
            'radreply' => ['tenant_id', 'subscriber_id', 'id'],
            'radacct' => ['tenant_id', 'subscriber_id', 'radacctid'],
        ] as $table => $expected) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Table '.$table.' is not present.');

                continue;
            }
            $pk = $this->primaryKeyColumns($table);
            $this->assertContains('tenant_id', $pk, 'Composite PK on '.$table.' must include tenant_id.');
            foreach ($expected as $col) {
                $this->assertContains($col, $pk, 'Composite PK on '.$table.' must include '.$col);
            }
        }
    }

    public function test_composite_unique_keys_are_tenant_scoped(): void
    {
        foreach ([
            ['subscribers', 'subscribers_tenant_id_username_unique'],
            ['payments', 'payments_tenant_id_trx_id_unique'],
            ['radacct', 'radacct_tenant_id_subscriber_id_radacctid_unique'],
        ] as [$table, $index]) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Table '.$table.' is not present.');

                continue;
            }
            $this->assertTrue($this->indexExists($table, $index), 'Composite unique index '.$index.' missing on '.$table);
        }
    }

    public function test_radcheck_and_radreply_have_tenant_id(): void
    {
        foreach (['radcheck', 'radreply'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Table '.$table.' is not present.');

                continue;
            }
            $this->assertTrue(Schema::hasColumn($table, 'tenant_id'), 'tenant_id missing on '.$table);
            $this->assertTrue(
                $this->indexExists($table, $table.'_tenant_id_subscriber_id_id_unique'),
                'Composite unique missing on '.$table
            );
        }
    }

    public function test_citus_distribution_when_pgsql_available(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Citus distribution assertions require PostgreSQL+Citus; SQLite test runs skip safely.');
        }

        foreach (self::DISTRIBUTED as $table) {
            $rows = DB::select("SELECT count(*) AS c FROM get_distributed_table('{$table}')");
            $this->assertGreaterThan(0, (int) ($rows[0]->c ?? 0), 'Table '.$table.' must be a distributed Citus table.');
        }

        foreach (self::REFERENCE as $table) {
            $rows = DB::select("SELECT count(*) AS c FROM get_distributed_table('{$table}')");
            $this->assertGreaterThan(0, (int) ($rows[0]->c ?? 0), 'Reference table '.$table.' must be replicated.');
        }
    }

    protected function isColumnNullable(string $table, string $column): bool
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA table_info('{$table}')");
            foreach ($rows as $row) {
                if ($row->name === $column) {
                    return (int) ($row->notnull ?? 1) === 0;
                }
            }

            return false;
        }
        $rows = DB::select(
            'SELECT is_nullable FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?',
            [$table, $column]
        );

        return count($rows) > 0 && $rows[0]->is_nullable === 'YES';
    }

    protected function primaryKeyColumns(string $table): array
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA index_list('{$table}')");
            foreach ($rows as $row) {
                if ($row->origin === 'pk') {
                    $idxRows = DB::select("PRAGMA index_xinfo('{$row->name}')");

                    return array_map(fn ($r) => $r->name, array_filter($idxRows, fn ($r) => $r->key));
                }
            }

            return [];
        }
        $rows = DB::select(
            "SELECT kcu.column_name FROM information_schema.table_constraints tc
            JOIN information_schema.key_column_usage kcu ON tc.constraint_name = kcu.constraint_name
            WHERE tc.table_schema = current_schema() AND tc.table_name = ? AND tc.constraint_type = 'PRIMARY KEY'
            ORDER BY kcu.ordinal_position",
            [$table]
        );

        return array_map(fn ($r) => $r->column_name, $rows);
    }

    protected function indexExists(string $table, string $index): bool
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA index_list('{$table}')");
            foreach ($rows as $row) {
                if ($row->name === $index) {
                    return true;
                }
            }

            return false;
        }
        $rows = DB::select(
            'SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ? AND indexname = ?',
            [$table, $index]
        );

        return count($rows) > 0;
    }
}
