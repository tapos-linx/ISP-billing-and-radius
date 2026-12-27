<?php

declare(strict_types=1);

namespace App\Services\Tenant;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fail-closed pre-auth/webhook/M2M tenant ID resolver for Wave 1B tables
 * (subscribers, invoices, hotspot_vouchers).
 *
 * Uses minimal read-only SECURITY DEFINER PostgreSQL functions returning ONLY
 * integer `tenant_id` (zero PII or row data) when available, with a safe
 * `->value('tenant_id')` fallback for non-PostgreSQL or pre-migration test DBs.
 */
final class PreAuthTenantResolver
{
    /** @var array<string, bool> */
    private static array $fnSupportCache = [];

    public static function resolveByInvoice(string $invoiceId, ?Connection $connection = null): ?int
    {
        if (! Str::isUuid($invoiceId)) {
            return null;
        }

        $conn = $connection ?? DB::connection();

        $activeTenantId = self::activeTenantId($conn);
        if ($activeTenantId !== null) {
            return $conn->table('invoices')
                ->where('tenant_id', $activeTenantId)
                ->where('invoice_id', $invoiceId)
                ->exists() ? $activeTenantId : null;
        }

        if (self::isSuperAdminActive($conn)) {
            return self::normalizeTenantId(
                $conn->table('invoices')->where('invoice_id', $invoiceId)->value('tenant_id')
            );
        }

        if ($conn->getDriverName() === 'pgsql' && self::hasFunction($conn, 'resolve_invoice_tenant_id')) {
            $row = $conn->selectOne('SELECT public.resolve_invoice_tenant_id(?::uuid) AS tenant_id', [$invoiceId]);

            return self::normalizeTenantId($row->tenant_id ?? null);
        }

        return self::normalizeTenantId(
            $conn->table('invoices')->where('invoice_id', $invoiceId)->value('tenant_id')
        );
    }

    public static function resolveBySubscriber(string $subscriberId, ?Connection $connection = null): ?int
    {
        if (! Str::isUuid($subscriberId)) {
            return null;
        }

        $conn = $connection ?? DB::connection();

        $activeTenantId = self::activeTenantId($conn);
        if ($activeTenantId !== null) {
            return $conn->table('subscribers')
                ->where('tenant_id', $activeTenantId)
                ->where('subscriber_id', $subscriberId)
                ->exists() ? $activeTenantId : null;
        }

        if (self::isSuperAdminActive($conn)) {
            return self::normalizeTenantId(
                $conn->table('subscribers')->where('subscriber_id', $subscriberId)->value('tenant_id')
            );
        }

        if ($conn->getDriverName() === 'pgsql' && self::hasFunction($conn, 'resolve_subscriber_tenant_id')) {
            $row = $conn->selectOne('SELECT public.resolve_subscriber_tenant_id(?::uuid) AS tenant_id', [$subscriberId]);

            return self::normalizeTenantId($row->tenant_id ?? null);
        }

        return self::normalizeTenantId(
            $conn->table('subscribers')->where('subscriber_id', $subscriberId)->value('tenant_id')
        );
    }

    public static function resolveByInvoiceAndSubscriber(
        string $invoiceId,
        string $subscriberId,
        ?Connection $connection = null
    ): ?int {
        if (! Str::isUuid($invoiceId) || ! Str::isUuid($subscriberId)) {
            return null;
        }

        $conn = $connection ?? DB::connection();

        $activeTenantId = self::activeTenantId($conn);
        if ($activeTenantId !== null) {
            return $conn->table('invoices')
                ->where('tenant_id', $activeTenantId)
                ->where('invoice_id', $invoiceId)
                ->where('subscriber_id', $subscriberId)
                ->exists() ? $activeTenantId : null;
        }

        if (self::isSuperAdminActive($conn)) {
            return self::normalizeTenantId(
                $conn->table('invoices')
                    ->where('invoice_id', $invoiceId)
                    ->where('subscriber_id', $subscriberId)
                    ->value('tenant_id')
            );
        }

        if ($conn->getDriverName() === 'pgsql' && self::hasFunction($conn, 'verify_invoice_subscriber_binding')) {
            $row = $conn->selectOne(
                'SELECT public.verify_invoice_subscriber_binding(?::uuid, ?::uuid) AS tenant_id',
                [$invoiceId, $subscriberId]
            );

            return self::normalizeTenantId($row->tenant_id ?? null);
        }

        return self::normalizeTenantId(
            $conn->table('invoices')
                ->where('invoice_id', $invoiceId)
                ->where('subscriber_id', $subscriberId)
                ->value('tenant_id')
        );
    }

    public static function resolveByVoucherCode(string $code, ?Connection $connection = null): ?int
    {
        $clean = trim($code);
        if ($clean === '') {
            return null;
        }

        $conn = $connection ?? DB::connection();

        $activeTenantId = self::activeTenantId($conn);
        if ($activeTenantId !== null) {
            return $conn->table('hotspot_vouchers')
                ->where('tenant_id', $activeTenantId)
                ->where('code', $clean)
                ->exists() ? $activeTenantId : null;
        }

        if (self::isSuperAdminActive($conn)) {
            return self::normalizeTenantId(
                $conn->table('hotspot_vouchers')->where('code', $clean)->value('tenant_id')
            );
        }

        if ($conn->getDriverName() === 'pgsql' && self::hasFunction($conn, 'resolve_voucher_tenant_id')) {
            $row = $conn->selectOne('SELECT public.resolve_voucher_tenant_id(?) AS tenant_id', [$clean]);

            return self::normalizeTenantId($row->tenant_id ?? null);
        }

        return self::normalizeTenantId(
            $conn->table('hotspot_vouchers')->where('code', $clean)->value('tenant_id')
        );
    }

    public static function flushCache(): void
    {
        self::$fnSupportCache = [];
    }

    private static function activeTenantId(Connection $conn): ?int
    {
        if ($conn->getDriverName() !== 'pgsql' || $conn->transactionLevel() === 0) {
            return null;
        }

        $row = $conn->selectOne("SELECT NULLIF(current_setting('app.current_tenant_id', true), '') AS tenant_id");

        return self::normalizeTenantId($row->tenant_id ?? null);
    }

    /**
     * When app.is_super_admin = 'true' is already active inside a transaction,
     * query directly as the current role rather than switching to a SECURITY
     * DEFINER owner (multi-node Citus 12.1 rejects querying a placement modified
     * in the same transaction by a different user with SQLSTATE[25001]).
     */
    private static function isSuperAdminActive(Connection $conn): bool
    {
        if ($conn->getDriverName() !== 'pgsql' || $conn->transactionLevel() === 0) {
            return false;
        }

        $row = $conn->selectOne("SELECT current_setting('app.is_super_admin', true) = 'true' AS ok");

        return (bool) ($row->ok ?? false);
    }

    private static function normalizeTenantId(mixed $value): ?int
    {
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            return null;
        }

        $tenantId = (int) $value;

        return $tenantId > 0 ? $tenantId : null;
    }

    private static function hasFunction(Connection $conn, string $name): bool
    {
        $cacheKey = ($conn->getName() ?? 'default').':'.$name;
        if (array_key_exists($cacheKey, self::$fnSupportCache)) {
            return self::$fnSupportCache[$cacheKey];
        }

        $row = $conn->selectOne(
            "SELECT 1 AS ok FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'public' AND p.proname = ? LIMIT 1",
            [$name]
        );
        $exists = $row !== null;
        self::$fnSupportCache[$cacheKey] = $exists;

        return $exists;
    }
}
