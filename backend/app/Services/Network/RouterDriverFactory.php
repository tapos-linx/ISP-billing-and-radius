<?php

declare(strict_types=1);

namespace App\Services\Network;

use App\Contracts\Network\RouterDriverInterface;
use App\Services\Network\Drivers\AccelPppRouterDriver;
use App\Services\Network\Drivers\CiscoRouterDriver;
use App\Services\Network\Drivers\HuaweiRouterDriver;
use App\Services\Network\Drivers\JuniperRouterDriver;
use App\Services\Network\Drivers\MikrotikRouterDriver;
use InvalidArgumentException;

class RouterDriverFactory
{
    /**
     * Resolve and return the appropriate RouterDriverInterface instance based on the vendor type.
     */
    public function make(string $vendorType): RouterDriverInterface
    {
        $normalizedVendor = strtolower(trim($vendorType));

        return match ($normalizedVendor) {
            'mikrotik', 'routeros' => app(MikrotikRouterDriver::class),
            'cisco', 'cisco_ios', 'asr' => app(CiscoRouterDriver::class),
            'huawei', 'huawei_vrp' => app(HuaweiRouterDriver::class),
            'juniper', 'junos' => app(JuniperRouterDriver::class),
            'accel_ppp', 'accel', 'radius' => app(AccelPppRouterDriver::class),
            default => throw new InvalidArgumentException("Unsupported router vendor type: [{$vendorType}]"),
        };
    }
}
