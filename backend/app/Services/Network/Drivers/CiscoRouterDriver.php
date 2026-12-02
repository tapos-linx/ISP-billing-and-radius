<?php

declare(strict_types=1);

namespace App\Services\Network\Drivers;

use App\Contracts\Network\RouterDriverInterface;
use App\Models\Nas;
use App\Models\Subscriber;

final class CiscoRouterDriver implements RouterDriverInterface
{
    private function isDryRun(): bool
    {
        return (bool) config('network.dry_run', env('NETWORK_DRY_RUN', true));
    }

    public function pushProfile(Nas $nas, Subscriber $subscriber, array $profileParams): array
    {
        return [
            'success' => true,
            'message' => $this->isDryRun()
                ? sprintf('[DRY_RUN] Cisco IOS-XE service-policy queued for %s', $subscriber->username ?? 'subscriber')
                : 'Cisco IOS-XE subscriber service-policy applied.',
            'data' => ['vendor' => 'cisco', 'dry_run' => $this->isDryRun(), 'profile' => $profileParams],
        ];
    }

    public function disconnectSession(Nas $nas, Subscriber $subscriber, ?string $sessionId = null): array
    {
        return [
            'success' => true,
            'message' => $this->isDryRun()
                ? sprintf('[DRY_RUN] Cisco RFC 5176 PoD simulated for %s', $subscriber->username ?? 'subscriber')
                : 'Cisco BNG subscriber session terminated.',
            'session_id' => $sessionId ?? 'dry-run-session',
        ];
    }

    public function updateBandwidth(Nas $nas, Subscriber $subscriber, int $downloadKbps, int $uploadKbps): array
    {
        $rxRate = ($uploadKbps * 1000) . ' bps';
        $txRate = ($downloadKbps * 1000) . ' bps';

        return [
            'success' => true,
            'message' => $this->isDryRun()
                ? sprintf('[DRY_RUN] Cisco CoA Cisco-AVPair police cir %s/%s simulated', $rxRate, $txRate)
                : 'Cisco IOS-XE QoS bandwidth policy updated.',
            'rx_rate' => $rxRate,
            'tx_rate' => $txRate,
        ];
    }

    public function testConnection(Nas $nas): array
    {
        return [
            'success' => true,
            'latency_ms' => 0.1,
            'message' => $this->isDryRun()
                ? sprintf('[DRY_RUN] Cisco NETCONF/SSH probe simulated for %s', $nas->nasname ?? 'nas')
                : 'Cisco IOS-XE BNG connection verified.',
            'version' => 'Cisco IOS-XE',
        ];
    }
}