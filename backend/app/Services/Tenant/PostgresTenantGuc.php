<?php

declare(strict_types=1);

namespace App\Services\Tenant;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Centralized PostgreSQL / Citus 12.1.3 tenant GUC manager.
 *
 * Dry-run verified on a 3-node citusdata/citus:12.1.3-alpine cluster:
 *  - `SELECT set_config(...)` for the tenant GUC is NOT propagated to
 *    worker shards by Citus 12.1.3 (even when `citus.propagate_set_commands` is set).
 *  - `SET LOCAL citus.propagate_set_commands = 'local'` followed by
 *    `SET LOCAL app.current_tenant_id = '<int>'` inside an active transaction
 *    IS propagated cleanly to worker shards and rolls back automatically.
 *  - Outside a transaction, session `SET` + `RESET` are used so non-transactional
 *    callers still propagate cleanly without leaking across requests.
 */
final class PostgresTenantGuc
{
    /** @var array<string, bool> */
    private static array $citusSupportCache = [];

    /**
     * Set `app.current_tenant_id` for the current transaction (`SET LOCAL`) or
     * session (`SET`), failing closed unless `$tenantId` is a strictly positive int.
     */
    public static function set(int $tenantId, ?Connection $connection = null): void
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Tenant ID must be a positive integer.');
        }

        $conn = $connection ?? DB::connection();
        if ($conn->getDriverName() !== 'pgsql') {
            return;
        }

        $hasCitus = self::supportsCitusPropagation($conn);

        if ($conn->transactionLevel() > 0) {
            if ($hasCitus) {
                $conn->statement("SET LOCAL citus.propagate_set_commands = 'local'");
            }
            $conn->statement("SET LOCAL app.current_tenant_id = '{$tenantId}'");
            $conn->statement("SET LOCAL app.is_super_admin = 'false'");

            return;
        }

        if ($hasCitus) {
            // Citus 12.1 accepts only 'none' or 'local' for propagate_set_commands.
            $conn->statement("SET citus.propagate_set_commands = 'local'");
        }
        $conn->statement("SET app.current_tenant_id = '{$tenantId}'");
        $conn->statement("SET app.is_super_admin = 'false'");
    }

    /**
     * Clear `app.current_tenant_id` fail-closed for the active transaction or session.
     */
    public static function clear(?Connection $connection = null): void
    {
        $conn = $connection ?? DB::connection();
        if ($conn->getDriverName() !== 'pgsql') {
            return;
        }

        $hasCitus = self::supportsCitusPropagation($conn);

        if ($conn->transactionLevel() > 0) {
            if ($hasCitus) {
                $conn->statement("SET LOCAL citus.propagate_set_commands = 'local'");
            }
            $conn->statement("SET LOCAL app.current_tenant_id = ''");
            $conn->statement("SET LOCAL app.is_super_admin = 'false'");

            return;
        }

        $conn->statement('RESET app.current_tenant_id');
        if ($hasCitus) {
            $conn->statement("SET citus.propagate_set_commands = 'local'");
        }
        $conn->statement("SET app.is_super_admin = 'false'");
        if ($hasCitus) {
            $conn->statement('RESET citus.propagate_set_commands');
        }
    }

    /**
     * Set `app.is_super_admin` flag. When enabled, also clears
     * `app.current_tenant_id` so RLS bypasses tenant scoping.
     */
    public static function setSuperAdmin(bool $enabled, ?Connection $connection = null): void
    {
        $conn = $connection ?? DB::connection();
        if ($conn->getDriverName() !== 'pgsql') {
            return;
        }

        $hasCitus = self::supportsCitusPropagation($conn);
        $flag = $enabled ? 'true' : 'false';

        if ($conn->transactionLevel() > 0) {
            if ($hasCitus) {
                $conn->statement("SET LOCAL citus.propagate_set_commands = 'local'");
            }
            if ($enabled) {
                $conn->statement("SET LOCAL app.current_tenant_id = ''");
            }
            $conn->statement("SET LOCAL app.is_super_admin = '{$flag}'");

            return;
        }

        if ($hasCitus) {
            $conn->statement("SET citus.propagate_set_commands = 'local'");
        }
        if ($enabled) {
            $conn->statement("SET app.current_tenant_id = ''");
        }
        $conn->statement("SET app.is_super_admin = '{$flag}'");
    }

    /**
     * Alias for clear() — resets transaction-local or session tenant GUCs fail-closed.
     */
    public static function reset(?Connection $connection = null): void
    {
        self::clear($connection);
    }

    /**
     * Reset cached Citus capability detection (useful in tests).
     */
    public static function flushCache(): void
    {
        self::$citusSupportCache = [];
    }

    private static function supportsCitusPropagation(Connection $conn): bool
    {
        $name = (string) ($conn->getName() ?? 'default');
        if (array_key_exists($name, self::$citusSupportCache)) {
            return self::$citusSupportCache[$name];
        }

        $row = $conn->selectOne(
            "SELECT 1 AS ok FROM pg_settings WHERE name = 'citus.propagate_set_commands' LIMIT 1"
        );
        $supported = $row !== null;
        self::$citusSupportCache[$name] = $supported;

        return $supported;
    }
}
