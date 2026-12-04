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

DO $$
DECLARE
    r record;
BEGIN
    FOR r IN
        SELECT tg.tgname::text AS trg_name, c.relname::text AS tbl_name
        FROM pg_trigger tg
        JOIN pg_class c ON c.oid = tg.tgrelid
        JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public'
          AND NOT tg.tgisinternal
          AND c.relname LIKE 'ledger_entries%'
    LOOP
        EXECUTE format('DROP TRIGGER IF EXISTS %I ON public.%I;', r.trg_name, r.tbl_name);
    END LOOP;

    FOR r IN
        SELECT c.relname::text AS tbl_name
        FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public'
          AND c.relkind IN ('r', 'p')
          AND c.relname LIKE 'billing_audit_logs%'
    LOOP
        BEGIN
            EXECUTE format('DROP TRIGGER IF EXISTS trg_protect_billing_audit_logs ON public.%I;', r.tbl_name);
            EXECUTE format('CREATE TRIGGER trg_protect_billing_audit_logs BEFORE UPDATE OR DELETE ON public.%I FOR EACH STATEMENT EXECUTE FUNCTION fn_prevent_append_only_mutation();', r.tbl_name);
            EXECUTE format('DROP RULE IF EXISTS billing_audit_logs_no_delete ON public.%I;', r.tbl_name);
            EXECUTE format('DROP RULE IF EXISTS billing_audit_logs_no_update ON public.%I;', r.tbl_name);
        EXCEPTION WHEN OTHERS THEN
            -- Citus reference tables do not support triggers; preserve append-only rules
            NULL;
        END;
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
    r record;
BEGIN
    FOR r IN
        SELECT c.relname::text AS tbl_name
        FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public'
          AND c.relkind IN ('r', 'p')
          AND c.relname LIKE 'billing_audit_logs%'
    LOOP
        EXECUTE format('DROP TRIGGER IF EXISTS trg_protect_billing_audit_logs ON public.%I;', r.tbl_name);
    END LOOP;
END $$;
SQL);
    }
};
