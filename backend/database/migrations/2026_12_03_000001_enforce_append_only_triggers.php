<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION fn_prevent_append_only_mutation()
RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'Table % is strictly append-only; % operations are prohibited.', TG_TABLE_NAME, TG_OP;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_protect_ledger_entries ON ledger_entries;

DO $$
DECLARE
    tbl text;
BEGIN
    FOR tbl IN
        SELECT c.relname::text
        FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public'
          AND (
              c.relname = 'billing_audit_logs'
              OR c.oid IN (
                  SELECT inhrelid FROM pg_inherits
                  WHERE inhparent = 'public.billing_audit_logs'::regclass
              )
          )
    LOOP
        EXECUTE format('DROP TRIGGER IF EXISTS trg_protect_billing_audit_logs ON public.%I;', tbl);
        EXECUTE format('CREATE TRIGGER trg_protect_billing_audit_logs BEFORE UPDATE OR DELETE ON public.%I FOR EACH ROW EXECUTE FUNCTION fn_prevent_append_only_mutation();', tbl);
    END LOOP;
END $$;
SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
DO $$
DECLARE
    tbl text;
BEGIN
    FOR tbl IN
        SELECT c.relname::text
        FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public'
          AND (
              c.relname = 'billing_audit_logs'
              OR c.oid IN (
                  SELECT inhrelid FROM pg_inherits
                  WHERE inhparent = 'public.billing_audit_logs'::regclass
              )
          )
    LOOP
        EXECUTE format('DROP TRIGGER IF EXISTS trg_protect_billing_audit_logs ON public.%I;', tbl);
    END LOOP;
END $$;
SQL);
    }
};
