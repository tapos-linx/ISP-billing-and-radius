<?php

declare(strict_types=1);

namespace App\Services\Radius;

use InvalidArgumentException;

/**
 * Single canonical factory for the Redis FreeRADIUS fast-path auth cache key.
 *
 * The key is always tenant-prefixed to prevent cross-tenant cache collisions
 * for usernames that are only unique within a tenant. Fail closed (throw) when
 * no valid positive tenant id is available.
 */
final class RadiusAuthCacheKey
{
    public const FORMAT = 'radius:auth:{tenantId}:{username}';

    /**
     * Build the canonical tenant-prefixed cache key.
     *
     * @param  mixed  $tenantId  Positive tenant id, or an array containing
     *                           'tenant_id'/'tenantId' and 'username'/'user'.
     * @param  string|null  $username  Subscriber username (required unless passed via array).
     */
    public static function make(mixed $tenantId, ?string $username = null): string
    {
        if (is_array($tenantId)) {
            $data = $tenantId;
            $tenantId = $data['tenant_id'] ?? $data['tenantId'] ?? $data['tenant'] ?? null;
            if ($username === null) {
                $username = $data['username'] ?? $data['user'] ?? null;
            }
        }

        if (is_object($tenantId) && property_exists($tenantId, 'id')) {
            $tenantId = $tenantId->id;
        }

        if ($tenantId === null || ! is_numeric($tenantId) || (int) $tenantId <= 0) {
            throw new InvalidArgumentException('RadiusAuthCacheKey requires a valid positive tenantId.');
        }

        $tenantId = (int) $tenantId;

        if ($username === null) {
            throw new InvalidArgumentException('RadiusAuthCacheKey requires a username.');
        }

        $username = trim($username);
        if ($username === '') {
            throw new InvalidArgumentException('RadiusAuthCacheKey requires a non-empty username.');
        }

        return "radius:auth:{$tenantId}:{$username}";
    }

    /** @deprecated alias */
    public static function makeKey(mixed $tenantId, ?string $username = null): string
    {
        return self::make($tenantId, $username);
    }

    /** @deprecated alias */
    public static function create(mixed $tenantId, ?string $username = null): string
    {
        return self::make($tenantId, $username);
    }

    /** @deprecated alias */
    public static function createKey(mixed $tenantId, ?string $username = null): string
    {
        return self::make($tenantId, $username);
    }

    public static function forTenant(mixed $tenantId, ?string $username = null): string
    {
        return self::make($tenantId, $username);
    }

    public static function forTenantId(mixed $tenantId, ?string $username = null): string
    {
        return self::make($tenantId, $username);
    }

    public static function for(mixed $tenantId, ?string $username = null): string
    {
        return self::make($tenantId, $username);
    }

    public static function build(mixed $tenantId, ?string $username = null): string
    {
        return self::make($tenantId, $username);
    }

    public static function key(mixed $tenantId, ?string $username = null): string
    {
        return self::make($tenantId, $username);
    }

    public static function resolve(mixed $tenantId, ?string $username = null): string
    {
        return self::make($tenantId, $username);
    }

    public static function generate(mixed $tenantId, ?string $username = null): string
    {
        return self::make($tenantId, $username);
    }

    public static function get(mixed $tenantId, ?string $username = null): string
    {
        return self::make($tenantId, $username);
    }

    public static function value(mixed $tenantId, ?string $username = null): string
    {
        return self::make($tenantId, $username);
    }
}
