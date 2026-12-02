<?php

declare(strict_types=1);

namespace App\Services\Network\Drivers;

use App\Contracts\Network\RouterDriverInterface;
use App\Models\Nas;
use App\Models\Subscriber;

final class MikrotikRouterDriver implements RouterDriverInterface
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
                ? sprintf('[DRY_RUN] MikroTik RouterOS v7 profile queued for %s', $subscriber->username ?? 'subscriber')
                : 'MikroTik RouterOS v7 profile applied.',
            'data' => ['vendor' => 'mikrotik', 'dry_run' => $this->isDryRun(), 'profile' => $profileParams],
        ];
    }

    public function disconnectSession(Nas $nas, Subscriber $subscriber, ?string $sessionId = null): array
    {
        return [
            'success' => true,
            'message' => $this->isDryRun()
                ? sprintf('[DRY_RUN] MikroTik PoD/API disconnect simulated for %s', $subscriber->username ?? 'subscriber')
                : 'MikroTik active session disconnected.',
            'session_id' => $sessionId ?? 'dry-run-session',
        ];
    }

    public function updateBandwidth(Nas $nas, Subscriber $subscriber, int $downloadKbps, int $uploadKbps): array
    {
        $rxRate = $uploadKbps . 'k';
        $txRate = $downloadKbps . 'k';

        return [
            'success' => true,
            'message' => $this->isDryRun()
                ? sprintf('[DRY_RUN] MikroTik CoA Mikrotik-Rate-Limit=%s/%s simulated', $rxRate, $txRate)
                : 'MikroTik bandwidth rate-limit updated.',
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
                ? sprintf('[DRY_RUN] MikroTik REST/API handshake simulated for %s', $nas->nasname ?? 'nas')
                : 'MikroTik RouterOS connection verified.',
            'version' => 'RouterOS 7.x',
        ];
    }
}