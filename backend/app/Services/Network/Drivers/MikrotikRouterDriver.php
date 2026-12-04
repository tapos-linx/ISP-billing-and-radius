<?php

declare(strict_types=1);

namespace App\Services\Network\Drivers;

use App\Contracts\Network\RouterDriverInterface;
use App\Models\BandwidthProfile;
use App\Models\Nas;
use App\Models\Package;
use App\Models\Subscriber;
use App\Services\Radius\RadiusCoaService;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class MikrotikRouterDriver implements RouterDriverInterface
{
    private ?Nas $nas = null;

    private function isDryRun(): bool
    {
        return (bool) Config::get('network.dry_run', true);
    }

    private function getNas(): ?Nas
    {
        return $this->nas;
    }

    private function setNas(Nas $nas): void
    {
        $this->nas = $nas;
    }

    private function getApiClient(): PendingRequest
    {
        $nas = $this->getNas();
        if (! $nas) {
            throw new \RuntimeException('NAS not set on driver');
        }

        $host = $nas->api_host ?? $nas->nasname;
        $port = $nas->api_port ?? 8728;
        $username = $nas->api_username ?? 'admin';
        $useTls = $nas->api_use_tls ?? true;

        $password = '';
        if (! empty($nas->api_password_encrypted)) {
            try {
                $password = decrypt((string) $nas->api_password_encrypted);
            } catch (\Throwable) {
                $password = (string) $nas->api_password_encrypted;
            }
        } elseif (! empty($nas->secret)) {
            $password = (string) $nas->secret;
        }

        $protocol = $useTls ? 'https' : 'http';
        $baseUrl = "{$protocol}://{$host}:{$port}/rest";

        return Http::withBasicAuth($username, $password)
            ->timeout(10)
            ->baseUrl($baseUrl);
    }

    public function pushProfile(Subscriber $subscriber, Package $package): array
    {
        if ($this->isDryRun()) {
            return [
                'success' => true,
                'message' => sprintf('[DRY_RUN] MikroTik RouterOS v7 profile queued for %s', $subscriber->username),
                'data' => ['vendor' => 'mikrotik', 'dry_run' => true, 'rate_limit' => $package->rate_limit],
            ];
        }

        try {
            // Create PPP profile on MikroTik
            $profileName = "pkg_{$package->package_id}";
            $rateLimit = $package->rate_limit;

            $response = $this->getApiClient()->put('/ppp/profile', [
                'name' => $profileName,
                'rate-limit' => $rateLimit,
                'local-address' => $package->local_address ?? '10.10.10.1',
                'remote-address' => $package->remote_address ?? 'pppoe_active_pool',
            ]);

            if (! $response->successful()) {
                throw new \RuntimeException('Failed to create PPP profile: '.$response->body());
            }

            // Apply profile to subscriber via CoA or API
            $nas = $this->getNas();
            if ($nas) {
                $coaService = app(RadiusCoaService::class);
                $coaService->changeBandwidthForUser($subscriber->username, $rateLimit, $subscriber->subscriber_id);
            }

            return [
                'success' => true,
                'message' => 'MikroTik RouterOS v7 profile applied.',
                'data' => ['vendor' => 'mikrotik', 'profile' => $profileName, 'rate_limit' => $rateLimit],
            ];
        } catch (\Throwable $e) {
            Log::error('Mikrotik pushProfile failed: '.$e->getMessage(), [
                'subscriber' => $subscriber->username,
                'package' => $package->name,
            ]);

            return [
                'success' => false,
                'message' => 'Failed to push profile: '.$e->getMessage(),
                'data' => ['vendor' => 'mikrotik', 'error' => $e->getMessage()],
            ];
        }
    }

    public function disconnectSession(string $sessionId, array $context = []): array
    {
        $username = (string) ($context['username'] ?? '');
        $nasIp = (string) ($context['nas_ip'] ?? '');

        if ($this->isDryRun()) {
            return [
                'success' => true,
                'message' => sprintf('[DRY_RUN] MikroTik PoD/API disconnect simulated for %s', $username),
                'session_id' => $sessionId,
            ];
        }

        try {
            // Try RADIUS PoD first
            $coaService = app(RadiusCoaService::class);
            $result = $coaService->disconnectSession(
                username: $username,
                nasIp: $nasIp,
                secret: (string) ($context['secret'] ?? ''),
                acctSessionId: $sessionId,
                coaPort: (int) ($context['coa_port'] ?? 3799)
            );

            if ($result) {
                return [
                    'success' => true,
                    'message' => 'MikroTik active session disconnected via RADIUS PoD.',
                    'session_id' => $sessionId,
                ];
            }

            // Fallback to REST API /ppp/active/remove
            $response = $this->getApiClient()->delete("/ppp/active/{$sessionId}");

            if ($response->successful()) {
                return [
                    'success' => true,
                    'message' => 'MikroTik active session disconnected via REST API.',
                    'session_id' => $sessionId,
                ];
            }

            throw new \RuntimeException('Failed to disconnect session: '.$response->body());
        } catch (\Throwable $e) {
            Log::error('Mikrotik disconnectSession failed: '.$e->getMessage(), [
                'username' => $username,
                'session_id' => $sessionId,
            ]);

            return [
                'success' => false,
                'message' => 'Failed to disconnect: '.$e->getMessage(),
                'session_id' => $sessionId,
            ];
        }
    }

    public function updateBandwidth(Subscriber $subscriber, BandwidthProfile $profile): array
    {
        $rxRate = $profile->getUploadRateString();
        $txRate = $profile->getDownloadRateString();
        $rateLimit = $profile->getMikrotikRateLimit();

        if ($this->isDryRun()) {
            return [
                'success' => true,
                'message' => sprintf('[DRY_RUN] MikroTik CoA Mikrotik-Rate-Limit=%s simulated', $rateLimit),
                'rx_rate' => $rxRate,
                'tx_rate' => $txRate,
            ];
        }

        try {
            $coaService = app(RadiusCoaService::class);
            $result = $coaService->changeBandwidthForUser($subscriber->username, $rateLimit, $subscriber->subscriber_id);

            if ($result) {
                return [
                    'success' => true,
                    'message' => 'MikroTik bandwidth rate-limit updated via CoA.',
                    'rx_rate' => $rxRate,
                    'tx_rate' => $txRate,
                ];
            }

            // Fallback to REST API (lookup active session in Citus-colocated radacct)
            $sessionId = (string) (DB::table('radacct')
                ->where('tenant_id', $subscriber->tenant_id)
                ->where('subscriber_id', $subscriber->subscriber_id)
                ->whereNull('acctstoptime')
                ->orderByDesc('acctstarttime')
                ->value('acctsessionid') ?? '');
            if ($sessionId !== '') {
                $response = $this->getApiClient()->put("/ppp/active/{$sessionId}", [
                    'rate-limit' => $rateLimit,
                ]);

                if ($response->successful()) {
                    return [
                        'success' => true,
                        'message' => 'MikroTik bandwidth rate-limit updated via REST API.',
                        'rx_rate' => $rxRate,
                        'tx_rate' => $txRate,
                    ];
                }
            }

            throw new \RuntimeException('Failed to update bandwidth');
        } catch (\Throwable $e) {
            Log::error('Mikrotik updateBandwidth failed: '.$e->getMessage(), [
                'subscriber' => $subscriber->username,
                'profile' => $profile->name,
            ]);

            return [
                'success' => false,
                'message' => 'Failed to update bandwidth: '.$e->getMessage(),
                'rx_rate' => $rxRate,
                'tx_rate' => $txRate,
            ];
        }
    }

    public function testConnection(): array
    {
        $nas = $this->getNas();
        $nasName = $nas->nasname ?? 'unknown';

        if ($this->isDryRun()) {
            return [
                'success' => true,
                'latency_ms' => 0.1,
                'message' => sprintf('[DRY_RUN] MikroTik REST/API handshake simulated for %s', $nasName),
                'version' => 'RouterOS 7.x',
            ];
        }

        $start = microtime(true);
        try {
            $response = $this->getApiClient()->get('/system/identity');
            $duration = (microtime(true) - $start) * 1000;

            if ($response->successful()) {
                $identity = $response->json('name') ?? 'MikroTik';

                return [
                    'success' => true,
                    'latency_ms' => round($duration, 2),
                    'message' => 'MikroTik RouterOS connection verified.',
                    'version' => 'RouterOS 7.x',
                    'identity' => $identity,
                ];
            }

            throw new \RuntimeException('API returned error: '.$response->body());
        } catch (\Throwable $e) {
            $duration = (microtime(true) - $start) * 1000;
            Log::error('Mikrotik testConnection failed: '.$e->getMessage(), ['nas' => $nasName]);

            return [
                'success' => false,
                'latency_ms' => round($duration, 2),
                'message' => 'Connection failed: '.$e->getMessage(),
                'version' => 'RouterOS 7.x',
            ];
        }
    }

    /**
     * Set NAS context for this driver instance
     */
    public function withNas(Nas $nas): self
    {
        $this->setNas($nas);

        return $this;
    }
}
