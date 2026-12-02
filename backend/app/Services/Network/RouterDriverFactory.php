<?php

declare(strict_types=1);

namespace App\Services\Network;

use App\Contracts\Network\RouterDriverInterface;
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
            'mikrotik', 'routeros' => app(\App\Services\Network\Drivers\MikrotikRouterDriver::class),
            'cisco', 'cisco_ios', 'asr' => app(\App\Services\Network\Drivers\CiscoRouterDriver::class),
            'huawei', 'huawei_vrp' => app(\App\Services\Network\Drivers\HuaweiRouterDriver::class),
            'juniper', 'junos' => app(\App\Services\Network\Drivers\JuniperRouterDriver::class),
            'accel_ppp', 'accel', 'radius' => app(\App\Services\Network\Drivers\AccelPppRouterDriver::class),
            default => throw new InvalidArgumentException("Unsupported router vendor type: [{$vendorType}]"),
        };
    }
}
