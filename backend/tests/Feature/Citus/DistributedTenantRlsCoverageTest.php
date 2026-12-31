<?php

declare(strict_types=1);

namespace Tests\Feature\Citus;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DistributedTenantRlsCoverageTest extends TestCase
{
    public function test_all_citus_tenant_tables_have_expected_placement_and_forced_rls(): void
    {
        if (DB::getDriverName() !== 'pgsql'
            || ! DB::scalar("SELECT EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'citus')")) {
            $this->markTestSkipped('Requires Citus metadata.');
        }

        $rows = DB::select(<<<'SQL'
            SELECT c.relname, COALESCE(ct.citus_table_type, 'local') AS citus_table_type, ct.distribution_column,
                   c.relrowsecurity, c.relforcerowsecurity,
                   p.cmd, p.qual, p.with_check, p.permissive
            FROM pg_class c
            JOIN pg_attribute a ON a.attrelid = c.oid
            LEFT JOIN pg_dist_partition d ON d.logicalrelid = c.oid
            LEFT JOIN pg_policies p ON p.schemaname = 'public'
                AND p.tablename = c.relname AND p.policyname = 'tenant_rls'
            LEFT JOIN citus_tables ct ON ct.table_name = c.oid
            WHERE c.relnamespace = 'public'::regnamespace
              AND a.attname = 'tenant_id' AND NOT a.attisdropped
              AND (d.logicalrelid IS NOT NULL OR c.relname IN ('dunning_events', 'hotspot_vouchers', 'promotions'))
            ORDER BY c.relname
            SQL);

        $expected = [
            'aaa_user_directory' => 'distributed:username',
            'cgnat_bindings' => 'distributed:subscriber_id',
            'cgnat_session_logs' => 'distributed:tenant_id',
            'compliance_report_audits' => 'distributed:tenant_id',
            'import_batch_item_radius_snapshots' => 'distributed:tenant_id',
            'import_batch_items' => 'distributed:tenant_id',
            'invoice_payment_allocations' => 'distributed:tenant_id',
            'invoices' => 'distributed:tenant_id',
            'nas' => 'reference',
            'onu_fault_events' => 'distributed:tenant_id',
            'onu_optical_telemetry' => 'distributed:tenant_id',
            'payments' => 'distributed:tenant_id',
            'radacct' => 'distributed:subscriber_id',
            'radcheck' => 'distributed:subscriber_id',
            'radreply' => 'distributed:subscriber_id',
            'router_config_backups' => 'distributed:tenant_id',
            'router_reconciliation_queue' => 'distributed:tenant_id',
            'dunning_events' => 'local',
            'hotspot_vouchers' => 'local',
            'promotions' => 'local',
            'subscribers' => 'distributed:subscriber_id',
            'tariffs' => 'reference',
        ];

        // Compare the full deparsed predicate, ignoring PostgreSQL display casts
        // and parentheses. Reject extra permissive branches on either path.
        $normalize = static fn (string $sql) => preg_replace('/::(?:text|bigint)|[()\s]/', '', $sql);
        $predicate = $normalize(<<<'SQL'
            current_setting('app.is_super_admin', true) = 'true'
            OR tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::bigint
            SQL);
        $actual = [];
        $unprotected = [];
        foreach ($rows as $row) {
            // Ledger replication is attempted before the extension migration.
            if ($row->relname === 'ledger_accounts') {
                $expected['ledger_accounts'] = 'reference';
            }
            $actual[$row->relname] = $row->citus_table_type === 'distributed'
                ? 'distributed:'.$row->distribution_column
                : $row->citus_table_type;

            $using = $normalize($row->qual ?? '');
            if (! $row->relrowsecurity || ! $row->relforcerowsecurity
                || $row->cmd !== 'ALL' || $row->permissive !== 'PERMISSIVE'
                || $using !== $predicate || $row->qual !== $row->with_check) {
                $unprotected[] = $row->relname;
            }
        }

        ksort($actual);
        ksort($expected);
        $this->assertSame($expected, $actual);
        $this->assertSame([], $unprotected, 'Missing forced tenant RLS on '.implode(', ', $unprotected));
    }
}
