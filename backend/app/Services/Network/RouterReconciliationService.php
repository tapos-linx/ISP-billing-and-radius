<?php

declare(strict_types=1);

namespace App\Services\Network;

use App\Models\Subscriber;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * SPEC-03: Router-vs-DB intent reconciliation & durable retry queue.
 *
 * Strictly compares DB subscriber intent against an offline/adapter router snapshot,
 * records idempotent drift rows with bounded exponential backoff, and never
 * performs blind destructive auto-deletes on router or subscriber records.
 */
final class RouterReconciliationService
{
    public const DRIFT_MISSING_ON_ROUTER = 'missing_on_router';

    public const DRIFT_UNAUTHORIZED_PPP = 'unauthorized_ppp';

    public const DRIFT_PROFILE_MISMATCH = 'profile_mismatch';

    public const DRIFT_STALE_SESSION = 'stale_session';

    public const MAX_ATTEMPTS = 5;

    private const BASE_BACKOFF_SECONDS = 30;

    private const MAX_BACKOFF_SECONDS = 3600;

    /**
     * @param  list<array{username: string, profile?: string|null}>  $routerUsers
     * @param  list<array{username: string, session_id?: string|null}>  $activeSessions
     * @return array{
     *   tenant_id: int,
     *   nas_id: int,
     *   total_drifts: int,
     *   counts: array{missing_on_router: int, unauthorized_ppp: int, profile_mismatch: int, stale_session: int},
     *   items: list<array{id: string, username: string, drift_type: string, status: string, attempt_count: int, next_retry_at: string|null, idempotency_key: string}>
     * }
     */
    public function reconcileSnapshot(
        int $tenantId,
        int $nasId,
        array $routerUsers,
        array $activeSessions = [],
        ?Carbon $now = null,
        bool $includeUnassigned = true,
    ): array {
        if ($tenantId <= 0 || $nasId <= 0) {
            throw new InvalidArgumentException('Reconciliation requires valid positive tenant_id and nas_id.');
        }

        $now = $now ?? Carbon::now();
        $tenantContext = app(TenantContext::class);
        $previousTenantId = $tenantContext->getTenantId();
        $previousSuperAdmin = $tenantContext->isSuperAdmin();

        try {
            return DB::transaction(function () use ($tenantId, $nasId, $routerUsers, $activeSessions, $now, $includeUnassigned, $tenantContext): array {
                $tenantContext->setTenantId($tenantId);
                PostgresTenantGuc::set($tenantId);

                // [17.4] Prefix map keys with 'u:' to prevent PHP integer-key coercion for numeric usernames (e.g. '10001').
                $dbSubscribers = [];
                foreach (
                    Subscriber::query()
                        ->forNas($nasId, includeUnassigned: $includeUnassigned)
                        ->get(['subscriber_id', 'username', 'status', 'bandwidth_profile']) as $row
                ) {
                    $uname = (string) $row->username;
                    $dbSubscribers['u:'.$uname] = $row;
                }

                $routerMap = [];
                foreach ($routerUsers as $entry) {
                    $username = trim((string) ($entry['username'] ?? ''));
                    if ($username === '') {
                        continue;
                    }
                    $routerMap['u:'.$username] = [
                        'username' => $username,
                        'profile' => isset($entry['profile']) ? (string) $entry['profile'] : null,
                    ];
                }

                $drifts = [];

                // 1. DB active subscribers missing from router or with profile mismatch.
                foreach ($dbSubscribers as $mapKey => $sub) {
                    $username = (string) $sub->username;
                    $status = (string) $sub->status;
                    $expectedProfile = $sub->bandwidth_profile !== null ? (string) $sub->bandwidth_profile : null;

                    if ($status === 'active') {
                        if (! array_key_exists($mapKey, $routerMap)) {
                            $drifts[] = [
                                'subscriber_id' => (string) $sub->subscriber_id,
                                'username' => $username,
                                'drift_type' => self::DRIFT_MISSING_ON_ROUTER,
                                'expected_value' => $expectedProfile,
                                'actual_value' => null,
                            ];
                        } elseif ($expectedProfile !== null && $routerMap[$mapKey]['profile'] !== null && $routerMap[$mapKey]['profile'] !== $expectedProfile) {
                            $drifts[] = [
                                'subscriber_id' => (string) $sub->subscriber_id,
                                'username' => $username,
                                'drift_type' => self::DRIFT_PROFILE_MISMATCH,
                                'expected_value' => $expectedProfile,
                                'actual_value' => $routerMap[$mapKey]['profile'],
                            ];
                        }
                    }
                }

                // 2. Router users not known in DB -> unauthorized PPP.
                foreach ($routerMap as $mapKey => $routerEntry) {
                    if (! array_key_exists($mapKey, $dbSubscribers)) {
                        $drifts[] = [
                            'subscriber_id' => null,
                            'username' => $routerEntry['username'],
                            'drift_type' => self::DRIFT_UNAUTHORIZED_PPP,
                            'expected_value' => null,
                            'actual_value' => $routerEntry['profile'],
                        ];
                    }
                }

                // 3. Active PPP sessions: unauthorized or stale (suspended/expired).
                foreach ($activeSessions as $session) {
                    $username = trim((string) ($session['username'] ?? ''));
                    if ($username === '') {
                        continue;
                    }
                    $mapKey = 'u:'.$username;

                    if (! array_key_exists($mapKey, $dbSubscribers)) {
                        $drifts[] = [
                            'subscriber_id' => null,
                            'username' => $username,
                            'drift_type' => self::DRIFT_UNAUTHORIZED_PPP,
                            'expected_value' => null,
                            'actual_value' => isset($session['session_id']) ? (string) $session['session_id'] : 'active_session',
                        ];
                    } else {
                        $sub = $dbSubscribers[$mapKey];
                        if (in_array((string) $sub->status, ['expired', 'suspended'], true)) {
                            $drifts[] = [
                                'subscriber_id' => (string) $sub->subscriber_id,
                                'username' => $username,
                                'drift_type' => self::DRIFT_STALE_SESSION,
                                'expected_value' => (string) $sub->status,
                                'actual_value' => isset($session['session_id']) ? (string) $session['session_id'] : 'active_session',
                            ];
                        }
                    }
                }

                $counts = [
                    self::DRIFT_MISSING_ON_ROUTER => 0,
                    self::DRIFT_UNAUTHORIZED_PPP => 0,
                    self::DRIFT_PROFILE_MISMATCH => 0,
                    self::DRIFT_STALE_SESSION => 0,
                ];
                $persisted = [];
                $seenKeys = [];

                foreach ($drifts as $drift) {
                    $idempotencyKey = hash('sha256', "{$tenantId}:{$nasId}:{$drift['username']}:{$drift['drift_type']}");
                    if (isset($seenKeys[$idempotencyKey])) {
                        continue;
                    }
                    $seenKeys[$idempotencyKey] = true;
                    $counts[$drift['drift_type']]++;

                    // [17.6] Serialize concurrent first-reconciliation upserts per (tenant_id, nas/username/drift).
                    if (DB::connection()->getDriverName() === 'pgsql') {
                        $unpacked = unpack('l', pack('l', crc32("spec03_reconcile:{$tenantId}:{$idempotencyKey}")));
                        $lockKey = $unpacked !== false ? (int) $unpacked[1] : 0;
                        DB::statement('SELECT pg_advisory_xact_lock(?, ?)', [$tenantId, $lockKey]);
                    }

                    $existing = DB::table('router_reconciliation_queue')
                        ->where('tenant_id', $tenantId)
                        ->where('idempotency_key', $idempotencyKey)
                        ->lockForUpdate()
                        ->first();

                    if ($existing !== null) {
                        $nextAttempt = ((int) $existing->attempt_count) + 1;
                        $backoffSeconds = self::backoffSeconds($nextAttempt);
                        $nextRetryAt = $now->copy()->addSeconds($backoffSeconds);
                        $nextStatus = $nextAttempt >= self::MAX_ATTEMPTS ? 'failed' : 'retrying';

                        DB::table('router_reconciliation_queue')
                            ->where('tenant_id', $tenantId)
                            ->where('id', (string) $existing->id)
                            ->update([
                                'status' => $nextStatus,
                                'attempt_count' => $nextAttempt,
                                'next_retry_at' => $nextRetryAt,
                                'expected_value' => $drift['expected_value'],
                                'actual_value' => $drift['actual_value'],
                                'updated_at' => $now,
                            ]);

                        $persisted[] = [
                            'id' => (string) $existing->id,
                            'username' => $drift['username'],
                            'drift_type' => $drift['drift_type'],
                            'status' => $nextStatus,
                            'attempt_count' => $nextAttempt,
                            'next_retry_at' => $nextRetryAt->toIso8601String(),
                            'idempotency_key' => $idempotencyKey,
                        ];
                    } else {
                        $id = (string) Str::uuid();
                        $nextRetryAt = $now->copy()->addSeconds(self::backoffSeconds(1));

                        DB::table('router_reconciliation_queue')->insert([
                            'id' => $id,
                            'tenant_id' => $tenantId,
                            'nas_id' => $nasId,
                            'subscriber_id' => $drift['subscriber_id'],
                            'username' => $drift['username'],
                            'drift_type' => $drift['drift_type'],
                            'status' => 'pending',
                            'expected_value' => $drift['expected_value'],
                            'actual_value' => $drift['actual_value'],
                            'attempt_count' => 1,
                            'next_retry_at' => $nextRetryAt,
                            'last_error' => null,
                            'idempotency_key' => $idempotencyKey,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);

                        $persisted[] = [
                            'id' => $id,
                            'username' => $drift['username'],
                            'drift_type' => $drift['drift_type'],
                            'status' => 'pending',
                            'attempt_count' => 1,
                            'next_retry_at' => $nextRetryAt->toIso8601String(),
                            'idempotency_key' => $idempotencyKey,
                        ];
                    }
                }

                // [17.5] Resolve previously open drift rows for this tenant/NAS no longer present in this snapshot.
                $resolveQuery = DB::table('router_reconciliation_queue')
                    ->where('tenant_id', $tenantId)
                    ->where('nas_id', $nasId)
                    ->whereIn('status', ['pending', 'retrying', 'failed']);

                $activeKeys = array_keys($seenKeys);
                if ($activeKeys !== []) {
                    $resolveQuery->whereNotIn('idempotency_key', $activeKeys);
                }

                $resolveQuery->update([
                    'status' => 'resolved',
                    'updated_at' => $now,
                ]);

                return [
                    'tenant_id' => $tenantId,
                    'nas_id' => $nasId,
                    'total_drifts' => count($persisted),
                    'counts' => $counts,
                    'items' => $persisted,
                ];
            });
        } finally {
            $tenantContext->setTenantId($previousTenantId);
            if ($previousSuperAdmin !== $tenantContext->isSuperAdmin()) {
                $tenantContext->setSuperAdmin($previousSuperAdmin);
            }
        }
    }

    /**
     * Record a retry failure with bounded exponential backoff.
     *
     * @return array{id: string, status: string, attempt_count: int, next_retry_at: string, last_error: string}
     */
    public function recordFailure(int $tenantId, string $queueId, string $error, ?Carbon $now = null): array
    {
        if ($tenantId <= 0 || trim($queueId) === '') {
            throw new InvalidArgumentException('Valid tenant_id and queueId are required.');
        }

        $now = $now ?? Carbon::now();
        $truncatedError = substr(trim($error), 0, 255);

        return DB::transaction(function () use ($tenantId, $queueId, $truncatedError, $now): array {
            PostgresTenantGuc::set($tenantId);

            $row = DB::table('router_reconciliation_queue')
                ->where('tenant_id', $tenantId)
                ->where('id', $queueId)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                throw new ModelNotFoundException("Reconciliation item '{$queueId}' not found for tenant {$tenantId}.");
            }

            $nextAttempt = ((int) $row->attempt_count) + 1;
            $nextStatus = $nextAttempt >= self::MAX_ATTEMPTS ? 'failed' : 'retrying';
            $nextRetryAt = $now->copy()->addSeconds(self::backoffSeconds($nextAttempt));

            DB::table('router_reconciliation_queue')
                ->where('tenant_id', $tenantId)
                ->where('id', $queueId)
                ->update([
                    'status' => $nextStatus,
                    'attempt_count' => $nextAttempt,
                    'next_retry_at' => $nextRetryAt,
                    'last_error' => $truncatedError,
                    'updated_at' => $now,
                ]);

            return [
                'id' => $queueId,
                'status' => $nextStatus,
                'attempt_count' => $nextAttempt,
                'next_retry_at' => $nextRetryAt->toIso8601String(),
                'last_error' => $truncatedError,
            ];
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listQueue(int $tenantId, ?string $status = null, int $limit = 100): array
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Valid positive tenant_id is required.');
        }

        $limit = max(1, min($limit, 500));

        return DB::transaction(function () use ($tenantId, $status, $limit): array {
            PostgresTenantGuc::set($tenantId);

            $query = DB::table('router_reconciliation_queue')
                ->where('tenant_id', $tenantId)
                ->orderByDesc('updated_at')
                ->limit($limit);

            if ($status !== null && trim($status) !== '') {
                $query->where('status', trim($status));
            }

            return array_values($query->get()->map(static fn (object $row): array => (array) $row)->all());
        });
    }

    public static function backoffSeconds(int $attemptCount): int
    {
        $exp = max(0, min($attemptCount - 1, 7));

        return min(self::MAX_BACKOFF_SECONDS, self::BASE_BACKOFF_SECONDS * (2 ** $exp));
    }
}
