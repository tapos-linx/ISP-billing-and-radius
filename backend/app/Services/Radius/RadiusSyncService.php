<?php

declare(strict_types=1);

namespace App\Services\Radius;

use App\Models\Nas;
use App\Models\Subscriber;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\PreAuthTenantResolver;
use App\Services\Tenant\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Stage 8 Vertical Slice 1:
 * Atomically synchronizes Citus subscriber state to FreeRADIUS (radcheck, radreply)
 * and warms the Redis 7 Fast-Path cache (<0.4ms auth lookup).
 * Phase 2: Multi-vendor VSA mapping based on NAS vendor_type.
 */
final class RadiusSyncService
{
    private const CACHE_TTL_SECONDS = 300;

    private const WALLED_GARDEN_POOL = 'walled_garden_pool';

    private const ACTIVE_POOL = 'pppoe_active_pool';

    /**
     * Redis eviction policy tuning notes:
     * - Sessions cache (radius:auth:*) -> use 'allkeys-lru' on dedicated Redis instance/db
     * - Queue/cache (default) -> use 'noeviction' or 'volatile-lru' to protect job queues
     * - For 7M sessions at 900s interim: ~7,778 interim updates/sec vs ~23,333 at 300s
     * - Separate Redis clusters/databases for sessions vs queues to avoid eviction conflicts
     */

    /**
     * P2-03: radcheck password attribute written for FreeRADIUS 3.2.
     * {SSHA} hashes are verified by rlm_pap / Auth-Type System.
     */
    private const RADCHECK_PASSWORD_ATTRIBUTE = 'SSHA-Password';

    /**
     * Sync subscriber credentials, rate-limit, and pool to Citus + Redis.
     * Uses multi-vendor VSA mapping based on the subscriber's NAS vendor_type.
     *
     * @param array{
     *   subscriber_id: string,
     *   username: string,
     *   password: string,
     *   rate_limit: string,
     *   status: string,
     *   nas_id?: int,
     *   tenant_id?: int
     * } $subscriber
     */
    public function syncSubscriber(array $subscriber): void
    {
        $username = trim($subscriber['username']);
        if ($username === '') {
            throw new RuntimeException('Subscriber username cannot be empty.');
        }

        $subId = $subscriber['subscriber_id'];
        $tenantId = isset($subscriber['tenant_id']) && (int) $subscriber['tenant_id'] > 0
            ? (int) $subscriber['tenant_id']
            : (app(TenantContext::class)->getTenantId() ?? PreAuthTenantResolver::resolveBySubscriber($subId));

        if ($tenantId === null || $tenantId <= 0) {
            throw new InvalidArgumentException("Cannot sync RADIUS subscriber '{$username}' without a valid positive tenant_id.");
        }

        $isActive = ($subscriber['status'] ?? 'active') === 'active';
        $targetPool = $isActive ? self::ACTIVE_POOL : self::WALLED_GARDEN_POOL;

        // Get NAS to determine vendor type for VSA mapping (tenant-scoped under Citus SET LOCAL)
        $nasId = $subscriber['nas_id'] ?? null;
        $vendorType = 'mikrotik';
        if ($nasId) {
            $nas = DB::transaction(function () use ($nasId, $tenantId): ?Nas {
                PostgresTenantGuc::set($tenantId);

                return Nas::query()
                    ->where('id', $nasId)
                    ->where('tenant_id', $tenantId)
                    ->first();
            });
            if ($nas) {
                $vendorType = $nas->getDriverVendorType();
            }
        }

        $vsaAttributes = $this->buildVendorReplyAttributes($vendorType, $subscriber['rate_limit'], $targetPool);

        $staleUsernames = DB::transaction(function () use ($subscriber, $subId, $username, $tenantId, $vsaAttributes, $targetPool): array {
            PostgresTenantGuc::set($tenantId);

            // 1. Upsert hashed SSHA-Password in username-distributed radcheck
            // FreeRADIUS 3.2 verifies {SSHA} via rlm_pap / Auth-Type System; never store plaintext.
            $hashedPassword = self::hashRadcheckPassword($subscriber['password']);
            DB::table('radcheck')
                ->where('subscriber_id', $subId)
                ->where('username', $username)
                ->where('tenant_id', $tenantId)
                ->where('attribute', 'Cleartext-Password')
                ->delete(); // purge any legacy plaintext credential
            $updatedPwd = DB::table('radcheck')
                ->where('subscriber_id', $subId)
                ->where('username', $username)
                ->where('tenant_id', $tenantId)
                ->where('attribute', self::RADCHECK_PASSWORD_ATTRIBUTE)
                ->update(['op' => ':=', 'value' => $hashedPassword]);

            if ($updatedPwd === 0) {
                DB::table('radcheck')->insert([
                    'subscriber_id' => $subId,
                    'username' => $username,
                    'tenant_id' => $tenantId,
                    'attribute' => self::RADCHECK_PASSWORD_ATTRIBUTE,
                    'op' => ':=',
                    'value' => $hashedPassword,
                ]);
            }

            // 2. Upsert vendor-specific rate-limit attributes in co-located radreply
            // First, delete existing vendor-specific rate attributes for this subscriber
            $rateAttributes = ['Mikrotik-Rate-Limit', 'cisco-avpair', 'Huawei-Input-Average-Rate', 'Huawei-Output-Average-Rate', 'ERX-Ingress-Policy-Name', 'ERX-Egress-Policy-Name', 'Accel-Rate-Limit'];
            DB::table('radreply')
                ->where('subscriber_id', $subId)
                ->where('username', $username)
                ->where('tenant_id', $tenantId)
                ->whereIn('attribute', $rateAttributes)
                ->delete();

            // Insert new vendor-specific attributes
            foreach ($vsaAttributes as $attr) {
                DB::table('radreply')->insert([
                    'subscriber_id' => $subId,
                    'username' => $username,
                    'tenant_id' => $tenantId,
                    'attribute' => $attr['attribute'],
                    'op' => $attr['op'],
                    'value' => $attr['value'],
                ]);
            }

            // 3. Upsert Framed-Pool (active vs walled_garden_pool)
            $updatedPool = DB::table('radreply')
                ->where('subscriber_id', $subId)
                ->where('username', $username)
                ->where('tenant_id', $tenantId)
                ->where('attribute', 'Framed-Pool')
                ->update(['op' => ':=', 'value' => $targetPool]);

            if ($updatedPool === 0) {
                DB::table('radreply')->insert([
                    'subscriber_id' => $subId,
                    'username' => $username,
                    'tenant_id' => $tenantId,
                    'attribute' => 'Framed-Pool',
                    'op' => ':=',
                    'value' => $targetPool,
                ]);
            }

            // 3b. Sync username-distributed aaa_user_directory (tenant-scoped, single-shard lookup)
            return $this->syncSubscriberDirectory($tenantId, $subId, $username, (string) ($subscriber['status'] ?? 'active'));
        });

        // 4. Keep Redis Fast-Path cache consistent outside DB lock:
        //    - Always evict stale usernames from renames.
        //    - Evict current key before refreshing (fail-closed on password change/suspend).
        //    - Only warm Redis for active subscribers; suspended/inactive fall back to SQL.
        foreach ($staleUsernames as $oldUsername) {
            $this->invalidateFastPathCache($tenantId, $oldUsername);
        }

        if ($isActive) {
            $this->invalidateFastPathCache($tenantId, $username);
            $this->refreshFastPathCache($username, $subscriber['password'], $subscriber['rate_limit'], $targetPool, $vendorType, $tenantId);
        } else {
            $this->invalidateFastPathCache($tenantId, $username);
        }
    }

    /**
     * Build vendor-specific RADIUS reply attributes based on vendor type.
     *
     * @return array<int, array{attribute: string, op: string, value: string}>
     */
    private function buildVendorReplyAttributes(string $vendorType, string $rateLimit, string $pool): array
    {
        $multiVendorVsa = app(MultiVendorVsaService::class);

        return $multiVendorVsa->formatVendorReply($vendorType, $rateLimit, $pool);
    }

    public function refreshFastPathCache(
        string $username,
        string $password,
        string $rateLimit,
        string $framedPool,
        string $vendorType = 'mikrotik',
        ?int $tenantId = null
    ): void {
        try {
            $vsaAttributes = $this->buildVendorReplyAttributes($vendorType, $rateLimit, $framedPool);

            // Get vendor-specific interim interval (default 900s, was 300s)
            $multiVendorVsa = app(MultiVendorVsaService::class);
            $interimInterval = $multiVendorVsa->getDefaultInterimInterval($vendorType);

            // Build cache payload with vendor-specific attributes
            $payload = [
                'password' => $password,
                'Framed-Pool' => $framedPool,
                'Acct-Interim-Interval' => $interimInterval,
                'vendor_type' => $vendorType,
            ];

            // Add vendor-specific rate attributes to cache
            foreach ($vsaAttributes as $attr) {
                $payload[$attr['attribute']] = $attr['value'];
            }

            // Canonical tenant-prefixed cache key (fail closed if tenantId missing/invalid).
            $cacheKey = RadiusAuthCacheKey::make($tenantId, $username);
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR);

            if ((bool) config('database.redis.aaa_cache.dedicated', false)) {
                Redis::connection('aaa_cache')->setex($cacheKey, self::CACHE_TTL_SECONDS, $encoded);
            } else {
                Redis::setex($cacheKey, self::CACHE_TTL_SECONDS, $encoded);
            }
        } catch (Throwable $e) {
            // Log warning; FreeRADIUS falls back to rlm_sql (two-step Task Count: 1) if Redis is unavailable
            logger()->warning('Redis Fast-Path cache refresh failed', [
                'username' => $username,
                'tenant_id' => $tenantId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Fail-closed eviction of a single tenant-scoped auth cache key.
     * Throws if tenantId is invalid or username is empty; logs and suppresses
     * Redis transport errors so DB state changes always succeed.
     */
    public function invalidateFastPathCache(int $tenantId, string $username): void
    {
        $cacheKey = RadiusAuthCacheKey::make($tenantId, $username);

        try {
            if ((bool) config('database.redis.aaa_cache.dedicated', false)) {
                Redis::connection('aaa_cache')->del($cacheKey);
            } else {
                Redis::del($cacheKey);
            }
        } catch (Throwable $e) {
            logger()->warning('Redis Fast-Path cache invalidation failed', [
                'username' => $username,
                'tenant_id' => $tenantId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Sync subscriber by model instance with full NAS context.
     */
    public function syncSubscriberModel(Subscriber $subscriber): void
    {
        $payload = [
            'subscriber_id' => $subscriber->subscriber_id,
            'username' => $subscriber->username,
            'password' => $subscriber->password ?? '',
            'rate_limit' => $subscriber->rate_limit ?? '20M/20M',
            'status' => $subscriber->status ?? 'active',
            'tenant_id' => (int) $subscriber->tenant_id,
        ];
        if ($subscriber->nas_id !== null) {
            $payload['nas_id'] = $subscriber->nas_id;
        }
        $this->syncSubscriber($payload);
    }

    /**
     * Upsert the subscriber's (tenant_id, username) -> subscriber_id directory
     * entry and purge any stale username mapping for the same subscriber (handles
     * subscriber renames cleanly). Caller must already be inside a tenant-scoped
     * transaction with PostgresTenantGuc::set($tenantId).
     *
     * @return list<string> Stale usernames removed during rename so caller can evict them from Redis.
     */
    private function syncSubscriberDirectory(int $tenantId, string $subscriberId, string $username, string $status): array
    {
        $now = now();

        /** @var list<string> $staleUsernames */
        $staleUsernames = DB::table('aaa_user_directory')
            ->where('tenant_id', $tenantId)
            ->where('subscriber_id', $subscriberId)
            ->where('username', '<>', $username)
            ->pluck('username')
            ->map(static fn (mixed $value): string => (string) $value)
            ->all();

        if ($staleUsernames !== []) {
            DB::table('aaa_user_directory')
                ->where('tenant_id', $tenantId)
                ->where('subscriber_id', $subscriberId)
                ->where('username', '<>', $username)
                ->delete();
        }

        $updated = DB::table('aaa_user_directory')
            ->where('tenant_id', $tenantId)
            ->where('username', $username)
            ->update([
                'subscriber_id' => $subscriberId,
                'status' => $status,
                'updated_at' => $now,
            ]);

        if ($updated === 0) {
            DB::table('aaa_user_directory')->insert([
                'tenant_id' => $tenantId,
                'username' => $username,
                'subscriber_id' => $subscriberId,
                'status' => $status,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $staleUsernames;
    }

    /**
     * Remove a subscriber's directory entry (tenant-scoped) and evict its auth cache.
     */
    public function removeSubscriberDirectory(int $tenantId, string $subscriberId, ?string $username = null): void
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('removeSubscriberDirectory requires a valid positive tenant_id.');
        }

        $trimmedUsername = $username !== null && trim($username) !== '' ? trim($username) : null;

        /** @var list<string> $deletedUsernames */
        $deletedUsernames = DB::transaction(function () use ($tenantId, $subscriberId, $trimmedUsername): array {
            PostgresTenantGuc::set($tenantId);

            $query = DB::table('aaa_user_directory')
                ->where('tenant_id', $tenantId)
                ->where('subscriber_id', $subscriberId);

            if ($trimmedUsername !== null) {
                $query->where('username', $trimmedUsername);
            }

            $usernames = (clone $query)
                ->pluck('username')
                ->map(static fn (mixed $value): string => (string) $value)
                ->all();

            $query->delete();

            return $usernames;
        });

        $toEvict = $deletedUsernames;
        if ($trimmedUsername !== null && ! in_array($trimmedUsername, $toEvict, true)) {
            $toEvict[] = $trimmedUsername;
        }

        foreach ($toEvict as $evictUsername) {
            if (trim($evictUsername) !== '') {
                $this->invalidateFastPathCache($tenantId, $evictUsername);
            }
        }
    }

    /**
     * Hash a subscriber password for FreeRADIUS 3.2 radcheck storage.
     *
     * Produces an SSHA-Password value ({SSHA} + base64(sha1(password + salt) . salt))
     * so plaintext passwords are never written to radcheck.
     */
    private static function hashRadcheckPassword(string $password): string
    {
        $salt = random_bytes(8);

        return '{SSHA}'.base64_encode(sha1($password.$salt, true).$salt);
    }
}
