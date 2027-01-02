<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Throwable;

/**
 * Crimson Obsidian Phase 2A — read-only Executive KPI projection service.
 *
 * Every projection is:
 *  - fail-closed: authenticated user, verified tenant_id, and per-KPI policy
 *    are checked BEFORE any cache read or cache write;
 *  - cache-key isolated per tenant + scope hash (zero PII in keys/logs);
 *  - single-flight locked with bounded wait/lease (no Citus shard stampedes);
 *  - bounded to 3000ms per query (`SET LOCAL statement_timeout`);
 *  - exact-math: all monetary aggregation happens in PostgreSQL numeric and is
 *    returned as decimal strings (never PHP float math);
 *  - honest: failed queries return `unavailable` and are NEVER cached as zero.
 */
final class ExecutiveKpiProjectionService
{
    public const KPI_MONTHLY_BILLED = 'monthly_billed';

    public const KPI_MONTHLY_COLLECTED = 'monthly_collected';

    public const KPI_OUTSTANDING_RECEIVABLES = 'outstanding_receivables';

    public const KPI_ONLINE_SUBSCRIBERS = 'online_subscribers';

    public const KPI_ACTIVE_RADIUS_SESSIONS = 'active_radius_sessions';

    public const KPI_STALE_RADIUS_SESSIONS = 'stale_radius_sessions';

    public const KPI_REVENUE_TREND_6M = 'revenue_trend_6m';

    public const TTL_OPERATIONAL = 60;

    public const TTL_TREND = 300;

    public const STALE_TTL_MULTIPLIER = 10;

    public const DEFAULT_RADIUS_FRESH_SECONDS = 2100;

    public const CACHE_PREFIX = 'co:p2a:v1';

    private const QUERY_TIMEOUT_MS = 3000;

    private const LOCK_WAIT_SECONDS = 3;

    private const LOCK_LEASE_SECONDS = 10;

    public function __construct(private readonly ?int $radiusFreshSeconds = null) {}

    /**
     * RADIUS freshness window in seconds (default 2 x 900s Acct-Interim-Interval + 300s grace).
     */
    public function freshSeconds(): int
    {
        $effective = $this->radiusFreshSeconds;

        if ($effective === null) {
            $configured = config('crimson_obsidian.radius_fresh_seconds');
            $effective = is_numeric($configured)
                ? (int) $configured
                : self::DEFAULT_RADIUS_FRESH_SECONDS;
        }

        return $effective > 0 ? $effective : self::DEFAULT_RADIUS_FRESH_SECONDS;
    }

    /**
     * Build the tenant + scope isolated cache key.
     * Format: co:p2a:v1:t{tenant_id}:s{scope_hash}:{kpi}[:f{fresh_seconds}] (no PII anywhere).
     */
    public static function cacheKey(int $tenantId, ?string $scope, string $kpi, ?int $freshSeconds = null): string
    {
        $normalizedScope = $scope !== null && trim($scope) !== '' ? trim($scope) : 'global';
        $scopeHash = substr(hash('sha256', $normalizedScope), 0, 16);

        $base = sprintf('%s:t%d:s%s:%s', self::CACHE_PREFIX, $tenantId, $scopeHash, $kpi);

        if ($freshSeconds !== null && $freshSeconds > 0) {
            return sprintf('%s:f%d', $base, $freshSeconds);
        }

        return $base;
    }

    /**
     * Build the companion bounded last-known-good stale cache key.
     */
    public static function staleCacheKey(int $tenantId, ?string $scope, string $kpi, ?int $freshSeconds = null): string
    {
        return self::cacheKey($tenantId, $scope, $kpi, $freshSeconds).':stale';
    }

    /**
     * Exact BDT decimal addition via BCMath (scale 2, zero PHP float math).
     *
     * @param  list<string>  $decimals
     * @return numeric-string
     */
    public static function sumDecimals(array $decimals): string
    {
        $total = '0.00';

        foreach ($decimals as $decimal) {
            $total = bcadd($total, self::normalizeDecimal($decimal), 2);
        }

        return $total;
    }

    /**
     * Normalize a numeric string to exact 2-decimal-place scale using BCMath.
     *
     * @return numeric-string
     */
    public static function normalizeDecimal(string $decimal): string
    {
        $trimmed = trim($decimal);
        if (! preg_match('/^-?\d+(\.\d+)?$/', $trimmed) || ! is_numeric($trimmed)) {
            return '0.00';
        }

        return bcadd($trimmed, '0', 2);
    }

    /**
     * @return array{status: string, value: mixed, as_of_utc: string, as_of_dhaka: string, ttl_seconds: int, cache_hit: bool}
     */
    public function getMonthlyBilled(?string $scope = null): array
    {
        return $this->project(
            self::KPI_MONTHLY_BILLED,
            self::TTL_OPERATIONAL,
            [Invoice::class],
            fn (int $tenantId, CarbonImmutable $nowUtc, CarbonImmutable $nowDhaka): string => $this->queryMonthlyBilled($tenantId, $nowDhaka),
            $scope,
        );
    }

    /**
     * @return array{status: string, value: mixed, as_of_utc: string, as_of_dhaka: string, ttl_seconds: int, cache_hit: bool}
     */
    public function getMonthlyCollected(?string $scope = null): array
    {
        return $this->project(
            self::KPI_MONTHLY_COLLECTED,
            self::TTL_OPERATIONAL,
            [Payment::class],
            fn (int $tenantId, CarbonImmutable $nowUtc, CarbonImmutable $nowDhaka): string => $this->queryMonthlyCollected($tenantId, $nowDhaka),
            $scope,
        );
    }

    /**
     * @return array{status: string, value: mixed, as_of_utc: string, as_of_dhaka: string, ttl_seconds: int, cache_hit: bool}
     */
    public function getOutstandingReceivables(?string $scope = null): array
    {
        return $this->project(
            self::KPI_OUTSTANDING_RECEIVABLES,
            self::TTL_OPERATIONAL,
            [Invoice::class],
            fn (int $tenantId): string => $this->queryOutstandingReceivables($tenantId),
            $scope,
        );
    }

    /**
     * @return array{status: string, value: mixed, as_of_utc: string, as_of_dhaka: string, ttl_seconds: int, cache_hit: bool}
     */
    public function getOnlineSubscribers(?string $scope = null): array
    {
        return $this->project(
            self::KPI_ONLINE_SUBSCRIBERS,
            self::TTL_OPERATIONAL,
            [Subscriber::class],
            fn (int $tenantId): int => $this->queryRadiusMetric($tenantId, 'online'),
            $scope,
            $this->freshSeconds(),
        );
    }

    /**
     * @return array{status: string, value: mixed, as_of_utc: string, as_of_dhaka: string, ttl_seconds: int, cache_hit: bool}
     */
    public function getActiveRadiusSessions(?string $scope = null): array
    {
        return $this->project(
            self::KPI_ACTIVE_RADIUS_SESSIONS,
            self::TTL_OPERATIONAL,
            [Subscriber::class],
            fn (int $tenantId): int => $this->queryRadiusMetric($tenantId, 'active'),
            $scope,
            $this->freshSeconds(),
        );
    }

    /**
     * @return array{status: string, value: mixed, as_of_utc: string, as_of_dhaka: string, ttl_seconds: int, cache_hit: bool}
     */
    public function getStaleRadiusSessions(?string $scope = null): array
    {
        return $this->project(
            self::KPI_STALE_RADIUS_SESSIONS,
            self::TTL_OPERATIONAL,
            [Subscriber::class],
            fn (int $tenantId): int => $this->queryRadiusMetric($tenantId, 'stale'),
            $scope,
            $this->freshSeconds(),
        );
    }

    /**
     * 6-month Billed vs Collected trend (never fabricated historical outstanding).
     *
     * @return array{status: string, value: mixed, as_of_utc: string, as_of_dhaka: string, ttl_seconds: int, cache_hit: bool}
     */
    public function getRevenueTrend(?string $scope = null): array
    {
        return $this->project(
            self::KPI_REVENUE_TREND_6M,
            self::TTL_TREND,
            [Invoice::class, Payment::class],
            fn (int $tenantId, CarbonImmutable $nowUtc, CarbonImmutable $nowDhaka): array => $this->queryRevenueTrend($tenantId, $nowDhaka),
            $scope,
        );
    }

    /**
     * @return array<string, array{status: string, value: mixed, as_of_utc: string, as_of_dhaka: string, ttl_seconds: int, cache_hit: bool}>
     */
    public function getOverview(?string $scope = null): array
    {
        return [
            self::KPI_MONTHLY_BILLED => $this->getMonthlyBilled($scope),
            self::KPI_MONTHLY_COLLECTED => $this->getMonthlyCollected($scope),
            self::KPI_OUTSTANDING_RECEIVABLES => $this->getOutstandingReceivables($scope),
            self::KPI_ONLINE_SUBSCRIBERS => $this->getOnlineSubscribers($scope),
            self::KPI_ACTIVE_RADIUS_SESSIONS => $this->getActiveRadiusSessions($scope),
            self::KPI_STALE_RADIUS_SESSIONS => $this->getStaleRadiusSessions($scope),
        ];
    }

    /**
     * @param  list<class-string>  $policyModels
     * @param  callable(int, CarbonImmutable, CarbonImmutable): mixed  $resolver
     * @return array{status: string, value: mixed, as_of_utc: string, as_of_dhaka: string, ttl_seconds: int, cache_hit: bool}
     */
    private function project(
        string $kpi,
        int $ttlSeconds,
        array $policyModels,
        callable $resolver,
        ?string $scope,
        ?int $freshSeconds = null,
    ): array {
        $nowUtc = CarbonImmutable::now('UTC');
        $nowDhaka = CarbonImmutable::now('Asia/Dhaka');

        $user = auth()->user();
        $tenantId = $this->resolveTenantId($user);

        // Fail closed before touching ANY cache entry (fresh or stale).
        if (! $user instanceof User || $tenantId === null) {
            return $this->envelope('forbidden', null, $nowUtc, $nowDhaka, $ttlSeconds, false);
        }

        foreach ($policyModels as $policyModel) {
            if (! Gate::forUser($user)->allows('viewAny', $policyModel)) {
                return $this->envelope('forbidden', null, $nowUtc, $nowDhaka, $ttlSeconds, false);
            }
        }

        $cacheKey = self::cacheKey($tenantId, $scope, $kpi, $freshSeconds);
        $staleKey = self::staleCacheKey($tenantId, $scope, $kpi, $freshSeconds);

        try {
            $cached = Cache::get($cacheKey);
            $hit = $this->cachedEnvelope($cached);
            if ($hit !== null) {
                return $hit;
            }
        } catch (Throwable) {
            // Cache backend unavailable: fall through to a direct bounded read.
            return $this->computeUncached($resolver, $tenantId, $ttlSeconds);
        }

        try {
            $lock = Cache::lock($cacheKey.':lock', self::LOCK_LEASE_SECONDS);

            return $lock->block(
                self::LOCK_WAIT_SECONDS,
                function () use ($cacheKey, $staleKey, $resolver, $tenantId, $ttlSeconds): array {
                    // Double-check inside the lock to avoid duplicate work after contention.
                    try {
                        $recheck = $this->cachedEnvelope(Cache::get($cacheKey));
                        if ($recheck !== null) {
                            return $recheck;
                        }
                    } catch (Throwable) {
                        // Ignore cache read failure here; still compute from the database.
                    }

                    $envelope = $this->computeEnvelope($resolver, $tenantId, $ttlSeconds);

                    if ($envelope['status'] === 'ok') {
                        try {
                            Cache::put($cacheKey, $envelope, $ttlSeconds);
                            Cache::put($staleKey, $envelope, $ttlSeconds * self::STALE_TTL_MULTIPLIER);
                        } catch (Throwable) {
                            // Cache write failure must not turn a successful read into an error.
                        }

                        return $envelope;
                    }

                    // Failed/empty refresh: return bounded last-known authorized value as `stale` if present.
                    return $this->staleFallback($staleKey, $ttlSeconds);
                },
            );
        } catch (LockTimeoutException) {
            // Another worker holds the lock: re-read fresh cache, then bounded stale key, else unavailable.
            try {
                $cached = $this->cachedEnvelope(Cache::get($cacheKey));
                if ($cached !== null) {
                    return $cached;
                }
            } catch (Throwable) {
                // fall through
            }

            return $this->staleFallback($staleKey, $ttlSeconds);
        } catch (Throwable) {
            // Lock infrastructure unavailable: compute directly without caching.
            return $this->computeUncached($resolver, $tenantId, $ttlSeconds);
        }
    }

    /**
     * Return a previously cached authorized value marked as `stale` with its
     * original timestamps, or `unavailable` when none exists.
     *
     * @return array{status: string, value: mixed, as_of_utc: string, as_of_dhaka: string, ttl_seconds: int, cache_hit: bool}
     */
    private function staleFallback(string $staleKey, int $ttlSeconds): array
    {
        try {
            $stale = $this->cachedEnvelope(Cache::get($staleKey));
            if ($stale !== null) {
                $stale['status'] = 'stale';
                $stale['cache_hit'] = true;

                return $stale;
            }
        } catch (Throwable) {
            // fall through to unavailable
        }

        return $this->envelope(
            'unavailable',
            null,
            CarbonImmutable::now('UTC'),
            CarbonImmutable::now('Asia/Dhaka'),
            $ttlSeconds,
            false,
        );
    }

    /**
     * Resolve and verify the tenant scope. Fail closed (null) when missing or inconsistent.
     */
    private function resolveTenantId(mixed $user): ?int
    {
        if (! $user instanceof User) {
            return null;
        }

        $contextTenant = null;

        try {
            if (class_exists(Filament::class)) {
                $filamentTenant = Filament::getTenant();
                if ($filamentTenant !== null) {
                    $key = (int) $filamentTenant->getKey();
                    if ($key > 0) {
                        $contextTenant = $key;
                    }
                }
            }
        } catch (Throwable) {
            // Filament context not booted (CLI/tests); fall back to TenantContext.
        }

        if ($contextTenant === null) {
            try {
                $tenantContextId = app(TenantContext::class)->getTenantId();
                if ($tenantContextId !== null && $tenantContextId > 0) {
                    $contextTenant = $tenantContextId;
                }
            } catch (Throwable) {
                // ignore
            }
        }

        $userTenant = $user->tenant_id !== null && (int) $user->tenant_id > 0
            ? (int) $user->tenant_id
            : null;

        if (app(RbacService::class)->normalizeRole((string) $user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return $contextTenant ?? $userTenant;
        }

        // Non-super users are pinned to their own tenant; a conflicting context fails closed.
        if ($userTenant === null) {
            return null;
        }

        if ($contextTenant !== null && $contextTenant !== $userTenant) {
            return null;
        }

        return $userTenant;
    }

    /**
     * @param  callable(int, CarbonImmutable, CarbonImmutable): mixed  $resolver
     * @return array{status: string, value: mixed, as_of_utc: string, as_of_dhaka: string, ttl_seconds: int, cache_hit: bool}
     */
    private function computeUncached(callable $resolver, int $tenantId, int $ttlSeconds): array
    {
        return $this->computeEnvelope($resolver, $tenantId, $ttlSeconds);
    }

    /**
     * @param  callable(int, CarbonImmutable, CarbonImmutable): mixed  $resolver
     * @return array{status: string, value: mixed, as_of_utc: string, as_of_dhaka: string, ttl_seconds: int, cache_hit: bool}
     */
    private function computeEnvelope(callable $resolver, int $tenantId, int $ttlSeconds): array
    {
        $nowUtc = CarbonImmutable::now('UTC');
        $nowDhaka = CarbonImmutable::now('Asia/Dhaka');

        try {
            $value = $resolver($tenantId, $nowUtc, $nowDhaka);

            if ($value === null) {
                return $this->envelope('unavailable', null, $nowUtc, $nowDhaka, $ttlSeconds, false);
            }

            return $this->envelope('ok', $value, $nowUtc, $nowDhaka, $ttlSeconds, false);
        } catch (Throwable) {
            // Never cache failed queries as zero.
            return $this->envelope('unavailable', null, $nowUtc, $nowDhaka, $ttlSeconds, false);
        }
    }

    /**
     * @return array{status: string, value: mixed, as_of_utc: string, as_of_dhaka: string, ttl_seconds: int, cache_hit: bool}|null
     */
    private function cachedEnvelope(mixed $cached): ?array
    {
        if (! is_array($cached)) {
            return null;
        }

        if (($cached['status'] ?? null) !== 'ok' || ! array_key_exists('value', $cached)) {
            return null;
        }

        $asOfUtc = $cached['as_of_utc'] ?? null;
        $asOfDhaka = $cached['as_of_dhaka'] ?? null;
        $ttl = $cached['ttl_seconds'] ?? null;

        if (! is_string($asOfUtc) || ! is_string($asOfDhaka) || ! is_int($ttl)) {
            return null;
        }

        return [
            'status' => 'ok',
            'value' => $cached['value'],
            'as_of_utc' => $asOfUtc,
            'as_of_dhaka' => $asOfDhaka,
            'ttl_seconds' => $ttl,
            'cache_hit' => true,
        ];
    }

    /**
     * @return array{status: string, value: mixed, as_of_utc: string, as_of_dhaka: string, ttl_seconds: int, cache_hit: bool}
     */
    private function envelope(
        string $status,
        mixed $value,
        CarbonImmutable $asOfUtc,
        CarbonImmutable $asOfDhaka,
        int $ttlSeconds,
        bool $cacheHit,
    ): array {
        return [
            'status' => $status,
            'value' => $value,
            'as_of_utc' => $asOfUtc->format('Y-m-d\TH:i:s\Z'),
            'as_of_dhaka' => $asOfDhaka->format('Y-m-d\TH:i:sP'),
            'ttl_seconds' => $ttlSeconds,
            'cache_hit' => $cacheHit,
        ];
    }

    /**
     * Run a read query inside a transaction with a bounded statement timeout and
     * the tenant PostgreSQL GUC applied (Citus + RLS safe).
     *
     * @template T
     *
     * @param  callable(): T  $query
     * @return T
     */
    private function boundedQuery(int $tenantId, callable $query): mixed
    {
        return DB::transaction(function () use ($tenantId, $query): mixed {
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement("SET LOCAL statement_timeout = '".self::QUERY_TIMEOUT_MS."ms'");
            }

            PostgresTenantGuc::set($tenantId);

            return $query();
        });
    }

    /**
     * Asia/Dhaka month boundary -> UTC half-open range [utcStart, utcNextStart).
     *
     * @return array{0: string, 1: string}
     */
    private function dhakaMonthUtcRange(CarbonImmutable $nowDhaka, int $monthOffset = 0): array
    {
        $startDhaka = $nowDhaka->startOfMonth()->addMonthsNoOverflow($monthOffset);
        $nextDhaka = $startDhaka->addMonthNoOverflow();

        return [
            $startDhaka->utc()->format('Y-m-d H:i:s'),
            $nextDhaka->utc()->format('Y-m-d H:i:s'),
        ];
    }

    private function queryMonthlyBilled(int $tenantId, CarbonImmutable $nowDhaka): string
    {
        [$utcStart, $utcNext] = $this->dhakaMonthUtcRange($nowDhaka);

        return $this->boundedQuery($tenantId, function () use ($tenantId, $utcStart, $utcNext): string {
            $row = DB::selectOne(
                "SELECT COALESCE(SUM(total_bdt), 0)::numeric(14,2)::text AS total
                 FROM invoices
                 WHERE tenant_id = ?
                   AND status NOT IN ('void', 'cancelled')
                   AND created_at >= ?
                   AND created_at < ?",
                [$tenantId, $utcStart, $utcNext],
            );

            if ($row === null) {
                throw new RuntimeException('Monthly billed projection returned no row.');
            }

            return self::normalizeDecimal((string) $row->total);
        });
    }

    private function queryMonthlyCollected(int $tenantId, CarbonImmutable $nowDhaka): string
    {
        [$utcStart, $utcNext] = $this->dhakaMonthUtcRange($nowDhaka);

        return $this->boundedQuery($tenantId, function () use ($tenantId, $utcStart, $utcNext): string {
            $row = DB::selectOne(
                "SELECT COALESCE(SUM(amount_bdt), 0)::numeric(14,2)::text AS total
                 FROM payments
                 WHERE tenant_id = ?
                   AND status IN ('settled', 'paid', 'completed')
                   AND paid_at >= ?
                   AND paid_at < ?",
                [$tenantId, $utcStart, $utcNext],
            );

            if ($row === null) {
                throw new RuntimeException('Monthly collected projection returned no row.');
            }

            return self::normalizeDecimal((string) $row->total);
        });
    }

    private function queryOutstandingReceivables(int $tenantId): string
    {
        return $this->boundedQuery($tenantId, function () use ($tenantId): string {
            $row = DB::selectOne(
                "SELECT COALESCE(SUM(GREATEST(total_bdt - COALESCE(paid_amount_bdt, 0), 0)), 0)::numeric(14,2)::text AS total
                 FROM invoices
                 WHERE tenant_id = ?
                   AND status IN ('unpaid', 'overdue', 'partial')",
                [$tenantId],
            );

            if ($row === null) {
                throw new RuntimeException('Outstanding receivables projection returned no row.');
            }

            return self::normalizeDecimal((string) $row->total);
        });
    }

    private function queryRadiusMetric(int $tenantId, string $mode): int
    {
        $fresh = $this->freshSeconds();

        return $this->boundedQuery($tenantId, function () use ($tenantId, $fresh, $mode): int {
            $sql = match ($mode) {
                'online' => 'SELECT COUNT(DISTINCT username) AS metric
                             FROM radacct
                             WHERE tenant_id = ?
                               AND acctstoptime IS NULL
                               AND acctupdatetime >= now() - make_interval(secs => ?)',
                'active' => 'SELECT COUNT(*) AS metric
                             FROM radacct
                             WHERE tenant_id = ?
                               AND acctstoptime IS NULL
                               AND acctupdatetime >= now() - make_interval(secs => ?)',
                default => 'SELECT COUNT(*) AS metric
                            FROM radacct
                            WHERE tenant_id = ?
                              AND acctstoptime IS NULL
                              AND (acctupdatetime IS NULL OR acctupdatetime < now() - make_interval(secs => ?))',
            };

            $row = DB::selectOne($sql, [$tenantId, $fresh]);

            if ($row === null) {
                throw new RuntimeException('RADIUS projection returned no row.');
            }

            return (int) $row->metric;
        });
    }

    /**
     * @return list<array{month: string, billed_bdt: string, collected_bdt: string}>
     */
    private function queryRevenueTrend(int $tenantId, CarbonImmutable $nowDhaka): array
    {
        $currentMonthStart = $nowDhaka->startOfMonth();
        $rangeStart = $currentMonthStart->subMonthsNoOverflow(5)->utc()->format('Y-m-d H:i:s');
        $rangeEnd = $currentMonthStart->addMonthNoOverflow()->utc()->format('Y-m-d H:i:s');

        $buckets = [];
        for ($i = 5; $i >= 0; $i--) {
            $month = $currentMonthStart->subMonthsNoOverflow($i)->format('Y-m');
            $buckets[$month] = [
                'month' => $month,
                'billed_bdt' => '0.00',
                'collected_bdt' => '0.00',
            ];
        }

        $billedRows = $this->boundedQuery($tenantId, function () use ($tenantId, $rangeStart, $rangeEnd): array {
            return DB::select(
                "SELECT to_char(date_trunc('month', (created_at AT TIME ZONE 'UTC') AT TIME ZONE 'Asia/Dhaka'), 'YYYY-MM') AS month,
                        COALESCE(SUM(total_bdt), 0)::numeric(14,2)::text AS total
                 FROM invoices
                 WHERE tenant_id = ?
                   AND status NOT IN ('void', 'cancelled')
                   AND created_at >= ?
                   AND created_at < ?
                 GROUP BY 1",
                [$tenantId, $rangeStart, $rangeEnd],
            );
        });

        $collectedRows = $this->boundedQuery($tenantId, function () use ($tenantId, $rangeStart, $rangeEnd): array {
            return DB::select(
                "SELECT to_char(date_trunc('month', (paid_at AT TIME ZONE 'UTC') AT TIME ZONE 'Asia/Dhaka'), 'YYYY-MM') AS month,
                        COALESCE(SUM(amount_bdt), 0)::numeric(14,2)::text AS total
                 FROM payments
                 WHERE tenant_id = ?
                   AND status IN ('settled', 'paid', 'completed')
                   AND paid_at >= ?
                   AND paid_at < ?
                 GROUP BY 1",
                [$tenantId, $rangeStart, $rangeEnd],
            );
        });

        foreach ($billedRows as $row) {
            $month = (string) ($row->month ?? '');
            if (isset($buckets[$month])) {
                $buckets[$month]['billed_bdt'] = self::normalizeDecimal((string) $row->total);
            }
        }

        foreach ($collectedRows as $row) {
            $month = (string) ($row->month ?? '');
            if (isset($buckets[$month])) {
                $buckets[$month]['collected_bdt'] = self::normalizeDecimal((string) $row->total);
            }
        }

        return array_values($buckets);
    }
}
