<?php

declare(strict_types=1);

namespace App\Services\Network;

use App\Contracts\Network\RouterDriverInterface;
use App\Models\Nas;
use App\Services\Network\Drivers\AccelPppRouterDriver;
use App\Services\Network\Drivers\CiscoRouterDriver;
use App\Services\Network\Drivers\HuaweiRouterDriver;
use App\Services\Network\Drivers\JuniperRouterDriver;
use App\Services\Network\Drivers\MikrotikRouterDriver;
use App\Services\Network\Drivers\OltTr069Driver;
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
            'olt_tr069', 'olt', 'tr069', 'gpon', 'xgspon' => app(OltTr069Driver::class),
            default => throw new InvalidArgumentException("Unsupported router vendor type: [{$vendorType}]"),
        };
    }

    /**
     * Create a driver instance with NAS context injected.
     */
    public function makeForNas(Nas $nas): RouterDriverInterface
    {
        $driver = $this->make((string) ($nas->vendor ?? 'mikrotik'));

        // Inject NAS context if driver supports it
        if (method_exists($driver, 'withNas')) {
            return $driver->withNas($nas);
        }

        return $driver;
    }
}
