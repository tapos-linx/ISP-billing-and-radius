<?php

declare(strict_types=1);

namespace App\Services\Radius;

final readonly class RadiusSessionTarget
{
    public function __construct(
        public int $tenantId,
        public string $subscriberId,
        public int $nasId,
        public string $nasIp,
        public string $acctSessionId,
    ) {}
}
