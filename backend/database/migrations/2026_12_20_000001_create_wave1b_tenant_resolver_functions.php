<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Wave 1B Pre-Resolution: Minimal read-only SECURITY DEFINER resolver functions
 * returning ONLY integer tenant_id (zero PII or row data) so unauthenticated
 * payment webhooks and M2M hotspot callbacks can resolve tenant context BEFORE
 * setting app.current_tenant_id under Citus 12.1.3 Variant C1 FORCE RLS.
 *
 * Security invariants:
 *  - SECURITY DEFINER with fixed `SET search_path = public, pg_temp`
 *  - Owned by current migration/DDL role (isp_admin)
 *  - REVOKE ALL FROM PUBLIC; GRANT EXECUTE ONLY to isp_app (when role exists)
 *  - Returns NULL on missing/unmatched identifiers (fail closed)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION public.resolve_invoice_tenant_id(p_invoice_id uuid)
RETURNS integer
LANGUAGE plpgsql
STABLE
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
DECLARE
    v_tenant_id integer;
BEGIN
    SELECT i.tenant_id
      INTO v_tenant_id
      FROM public.invoices AS i
     WHERE i.invoice_id = p_invoice_id
     LIMIT 1;

    RETURN v_tenant_id;
END;
$$;

CREATE OR REPLACE FUNCTION public.resolve_subscriber_tenant_id(p_subscriber_id uuid)
RETURNS integer
LANGUAGE plpgsql
STABLE
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
DECLARE
    v_tenant_id integer;
BEGIN
    SELECT s.tenant_id
      INTO v_tenant_id
      FROM public.subscribers AS s
     WHERE s.subscriber_id::uuid = p_subscriber_id
     LIMIT 1;

    RETURN v_tenant_id;
END;
$$;

CREATE OR REPLACE FUNCTION public.verify_invoice_subscriber_binding(p_invoice_id uuid, p_subscriber_id uuid)
RETURNS integer
LANGUAGE plpgsql
STABLE
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
DECLARE
    v_tenant_id integer;
BEGIN
    SELECT i.tenant_id
      INTO v_tenant_id
      FROM public.invoices AS i
     WHERE i.invoice_id = p_invoice_id
       AND i.subscriber_id::uuid = p_subscriber_id
     LIMIT 1;

    RETURN v_tenant_id;
END;
$$;

CREATE OR REPLACE FUNCTION public.resolve_voucher_tenant_id(p_code text)
RETURNS integer
LANGUAGE plpgsql
STABLE
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
DECLARE
    v_tenant_id integer;
BEGIN
    SELECT v.tenant_id
      INTO v_tenant_id
      FROM public.hotspot_vouchers AS v
     WHERE v.code = p_code
     LIMIT 1;

    RETURN v_tenant_id;
END;
$$;

REVOKE ALL ON FUNCTION public.resolve_invoice_tenant_id(uuid) FROM PUBLIC;
REVOKE ALL ON FUNCTION public.resolve_subscriber_tenant_id(uuid) FROM PUBLIC;
REVOKE ALL ON FUNCTION public.verify_invoice_subscriber_binding(uuid, uuid) FROM PUBLIC;
REVOKE ALL ON FUNCTION public.resolve_voucher_tenant_id(text) FROM PUBLIC;

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'isp_app') THEN
        GRANT EXECUTE ON FUNCTION public.resolve_invoice_tenant_id(uuid) TO isp_app;
        GRANT EXECUTE ON FUNCTION public.resolve_subscriber_tenant_id(uuid) TO isp_app;
        GRANT EXECUTE ON FUNCTION public.verify_invoice_subscriber_binding(uuid, uuid) TO isp_app;
        GRANT EXECUTE ON FUNCTION public.resolve_voucher_tenant_id(text) TO isp_app;
    END IF;
END $$;
SQL);
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
DROP FUNCTION IF EXISTS public.resolve_invoice_tenant_id(uuid);
DROP FUNCTION IF EXISTS public.resolve_subscriber_tenant_id(uuid);
DROP FUNCTION IF EXISTS public.verify_invoice_subscriber_binding(uuid, uuid);
DROP FUNCTION IF EXISTS public.resolve_voucher_tenant_id(text);
SQL);
    }
};
