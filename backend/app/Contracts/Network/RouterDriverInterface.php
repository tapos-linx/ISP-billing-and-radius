<?php

declare(strict_types=1);

namespace App\Contracts\Network;

use App\Models\BandwidthProfile;
use App\Models\Package;
use App\Models\Subscriber;

/**
 * Interface RouterDriverInterface
 *
 * Defines the contract for all vendor-specific router drivers.
 * Each driver must implement pushProfile, disconnectSession, updateBandwidth, and testConnection.
 */
interface RouterDriverInterface
{
    /**
     * Push or configure a service profile/subscriber profile on the router.
     *
     * @return array{success: bool, message: string, data?: array}
     */
    public function pushProfile(Subscriber $subscriber, Package $package): array;

    /**
     * Disconnect an active subscriber session (e.g., via CoA/PoD or API termination).
     *
     * @return array{success: bool, message: string, session_id?: string}
     */
    public function disconnectSession(string $sessionId, array $context = []): array;

    /**
     * Update active bandwidth limits or rate-limiting rules for a subscriber.
     *
     * @return array{success: bool, message: string, rx_rate?: string, tx_rate?: string}
     */
    public function updateBandwidth(Subscriber $subscriber, BandwidthProfile $profile): array;

    /**
     * Test connectivity and authentication/API responsiveness with the router NAS device.
     *
     * @return array{success: bool, latency_ms: float, message: string, version?: string}
     */
    public function testConnection(): array;
}
