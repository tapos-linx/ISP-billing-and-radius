<?php

declare(strict_types=1);

namespace App\Contracts\Network;

use App\Models\Nas;
use App\Models\Subscriber;

interface RouterDriverInterface
{
    /**
     * Push or configure a service profile/subscriber profile on the router.
     *
     * @return array{success: bool, message: string, data?: array}
     */
    public function pushProfile(Nas $nas, Subscriber $subscriber, array $profileParams): array;

    /**
     * Disconnect an active subscriber session (e.g., via CoA/PoD or API termination).
     *
     * @return array{success: bool, message: string, session_id?: string}
     */
    public function disconnectSession(Nas $nas, Subscriber $subscriber, ?string $sessionId = null): array;

    /**
     * Update active bandwidth limits or rate-limiting rules for a subscriber.
     *
     * @return array{success: bool, message: string, rx_rate?: string, tx_rate?: string}
     */
    public function updateBandwidth(Nas $nas, Subscriber $subscriber, int $downloadKbps, int $uploadKbps): array;

    /**
     * Test connectivity and authentication/API responsiveness with the router NAS device.
     *
     * @return array{success: bool, latency_ms: float, message: string, version?: string}
     */
    public function testConnection(Nas $nas): array;
}
