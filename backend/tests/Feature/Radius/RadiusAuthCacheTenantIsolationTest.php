<?php

declare(strict_types=1);

namespace Tests\Feature\Radius;

use App\Services\Radius\RadiusAuthCacheKey;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class RadiusAuthCacheTenantIsolationTest extends TestCase
{
    public function test_same_username_across_two_tenants_uses_isolated_keys(): void
    {
        $keyTenantOne = RadiusAuthCacheKey::make(1, 'sameuser');
        $keyTenantTwo = RadiusAuthCacheKey::make(2, 'sameuser');

        $this->assertNotSame($keyTenantOne, $keyTenantTwo);
        $this->assertStringContainsString('1', $keyTenantOne);
        $this->assertStringContainsString('2', $keyTenantTwo);
    }

    public function test_missing_tenant_fails_closed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RadiusAuthCacheKey::make(0, 'sameuser');
    }

    public function test_null_tenant_fails_closed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RadiusAuthCacheKey::make(null, 'sameuser');
    }

    public function test_empty_username_fails_closed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RadiusAuthCacheKey::make(1, '');
    }
}
