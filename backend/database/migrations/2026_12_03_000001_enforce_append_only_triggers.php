<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION fn_prevent_append_only_mutation()
RETURNS TRIGGER AS $$
BEGIN
    RAISE EXCEPTION 'Table % is strictly append-only; % operations are prohibited.', TG_TABLE_NAME, TG_OP;
END;
$$ LANGUAGE plpgsql;
SQL);

        $tables = ['billing_audit_logs', 'journal_entries', 'journal_entry_lines', 'ledger_entries', 'general_ledger_entries'];
        foreach ($tables as $table) {
            if (Schema::hasTable($table)) {
                DB::unprepared("DROP TRIGGER IF EXISTS trg_protect_{$table} ON \"{$table}\";");
                DB::unprepared("CREATE TRIGGER trg_protect_{$table} BEFORE UPDATE OR DELETE ON \"{$table}\" FOR EACH ROW EXECUTE FUNCTION fn_prevent_append_only_mutation();");
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $tables = ['billing_audit_logs', 'journal_entries', 'journal_entry_lines', 'ledger_entries', 'general_ledger_entries'];
        foreach ($tables as $table) {
            if (Schema::hasTable($table)) {
                DB::unprepared("DROP TRIGGER IF EXISTS trg_protect_{$table} ON \"{$table}\";");
            }
        }
    }
};