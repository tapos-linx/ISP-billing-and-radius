<?php

declare(strict_types=1);

namespace App\Services\Network\Drivers;

use App\Contracts\Network\RouterDriverInterface;
use App\Models\Nas;
use App\Models\Subscriber;
use App\Models\Package;
use App\Models\BandwidthProfile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

final class CiscoRouterDriver implements RouterDriverInterface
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

    private function executeSshCommand(string $command): array
    {
        $nas = $this->getNas();
        if (!$nas) {
            throw new \RuntimeException('NAS not set on driver');
        }

        $host = $nas->nasname;
        $port = $nas->ssh_port ?? 22;
        $username = $nas->api_username ?? 'admin';

        $password = '';
        if (!empty($nas->api_password_encrypted)) {
            try {
                $password = decrypt((string) $nas->api_password_encrypted);
            } catch (\Throwable) {
                $password = (string) $nas->api_password_encrypted;
            }
        } elseif (!empty($nas->secret)) {
            $password = (string) $nas->secret;
        }

        $sshCmd = "ssh -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null -p {$port} {$username}@{$host} '{$command}'";

        $result = Process::run($sshCmd);
        return [
            'success' => $result->successful(),
            'output' => $result->output(),
            'error' => $result->errorOutput(),
        ];
    }

    public function pushProfile(Subscriber $subscriber, Package $package): array
    {
        $rateLimit = $package->rate_limit;
        [$downStr, $upStr] = explode('/', $rateLimit);
        $downBps = $this->parseRateToBps($downStr);
        $upBps = $this->parseRateToBps($upStr);

        if ($this->isDryRun()) {
            return [
                'success' => true,
                'message' => sprintf('[DRY_RUN] Cisco IOS-XE service-policy queued for %s', $subscriber->username),
                'data' => ['vendor' => 'cisco', 'dry_run' => true, 'rate_limit' => $rateLimit],
            ];
        }

        try {
            // Cisco IOS-XE BNG: Apply service-policy with police rates
            $policyName = "POL_{$package->package_id}";
            $commands = [
                "configure terminal",
                "policy-map {$policyName}",
                " class class-default",
                "  police cir {$upBps} bc 8000 be 8000 conform-action transmit exceed-action drop",
                "  police cir {$downBps} bc 8000 be 8000 conform-action transmit exceed-action drop",
                "exit",
                "exit",
                "subscriber profile {$subscriber->username}",
                " service-policy output {$policyName}",
                "end",
                "write memory",
            ];

            $fullCommand = implode('; ', $commands);
            $result = $this->executeSshCommand($fullCommand);

            if (!$result['success']) {
                throw new \RuntimeException('SSH command failed: ' . $result['error']);
            }

            // Also trigger CoA for immediate effect
            $coaService = app(\App\Services\Radius\RadiusCoaService::class);
            $coaService->changeBandwidthForUser($subscriber->username, $rateLimit, $subscriber->subscriber_id);

            return [
                'success' => true,
                'message' => 'Cisco IOS-XE subscriber service-policy applied.',
                'data' => ['vendor' => 'cisco', 'policy' => $policyName, 'rate_limit' => $rateLimit],
            ];
        } catch (\Throwable $e) {
            Log::error('Cisco pushProfile failed: ' . $e->getMessage(), [
                'subscriber' => $subscriber->username,
                'package' => $package->name,
            ]);
            return [
                'success' => false,
                'message' => 'Failed to push profile: ' . $e->getMessage(),
                'data' => ['vendor' => 'cisco', 'error' => $e->getMessage()],
            ];
        }
    }

    public function disconnectSession(string $sessionId, array $context = []): array
    {
        $username = $context['username'] ?? '';
        $nasIp = $context['nas_ip'] ?? '';

        if ($this->isDryRun()) {
            return [
                'success' => true,
                'message' => sprintf('[DRY_RUN] Cisco RFC 5176 PoD simulated for %s', $username),
                'session_id' => $sessionId,
            ];
        }

        try {
            // Try RADIUS PoD first
            $coaService = app(\App\Services\Radius\RadiusCoaService::class);
            $result = $coaService->disconnectSession(
                username: $username,
                nasIp: $nasIp,
                secret: $context['secret'] ?? '',
                acctSessionId: $sessionId,
                coaPort: $context['coa_port'] ?? 3799
            );

            if ($result) {
                return [
                    'success' => true,
                    'message' => 'Cisco BNG subscriber session terminated via RADIUS PoD.',
                    'session_id' => $sessionId,
                ];
            }

            // Fallback to SSH: clear subscriber session
            $command = "clear subscriber session id {$sessionId}";
            $result = $this->executeSshCommand($command);

            if ($result['success']) {
                return [
                    'success' => true,
                    'message' => 'Cisco BNG active session disconnected via SSH.',
                    'session_id' => $sessionId,
                ];
            }

            throw new \RuntimeException('SSH command failed: ' . $result['error']);
        } catch (\Throwable $e) {
            Log::error('Cisco disconnectSession failed: ' . $e->getMessage(), [
                'username' => $username,
                'session_id' => $sessionId,
            ]);
            return [
                'success' => false,
                'message' => 'Failed to disconnect: ' . $e->getMessage(),
                'session_id' => $sessionId,
            ];
        }
    }

    public function updateBandwidth(Subscriber $subscriber, BandwidthProfile $profile): array
    {
        $rxRate = ($profile->upload_kbps * 1000) . ' bps';
        $txRate = ($profile->download_kbps * 1000) . ' bps';
        $rateLimit = $profile->getMikrotikRateLimit(); // Reuse parsing logic

        if ($this->isDryRun()) {
            return [
                'success' => true,
                'message' => sprintf('[DRY_RUN] Cisco CoA Cisco-AVPair police cir %s/%s simulated', $rxRate, $txRate),
                'rx_rate' => $rxRate,
                'tx_rate' => $txRate,
            ];
        }

        try {
            $coaService = app(\App\Services\Radius\RadiusCoaService::class);
            $result = $coaService->changeBandwidthForUser($subscriber->username, $rateLimit, $subscriber->subscriber_id);

            if ($result) {
                return [
                    'success' => true,
                    'message' => 'Cisco IOS-XE QoS bandwidth policy updated via CoA.',
                    'rx_rate' => $rxRate,
                    'tx_rate' => $txRate,
                ];
            }

            // Fallback to SSH: update policy-map
            $policyName = "POL_{$subscriber->username}";
            $downBps = $profile->download_kbps * 1000;
            $upBps = $profile->upload_kbps * 1000;
            $command = "configure terminal; policy-map {$policyName}; class class-default; police cir {$upBps} bc 8000 be 8000 conform-action transmit exceed-action drop; police cir {$downBps} bc 8000 be 8000 conform-action transmit exceed-action drop; end; write memory";
            $result = $this->executeSshCommand($command);

            if ($result['success']) {
                return [
                    'success' => true,
                    'message' => 'Cisco IOS-XE QoS bandwidth policy updated via SSH.',
                    'rx_rate' => $rxRate,
                    'tx_rate' => $txRate,
                ];
            }

            throw new \RuntimeException('SSH command failed: ' . $result['error']);
        } catch (\Throwable $e) {
            Log::error('Cisco updateBandwidth failed: ' . $e->getMessage(), [
                'subscriber' => $subscriber->username,
                'profile' => $profile->name,
            ]);
            return [
                'success' => false,
                'message' => 'Failed to update bandwidth: ' . $e->getMessage(),
                'rx_rate' => $rxRate,
                'tx_rate' => $txRate,
            ];
        }
    }

    public function testConnection(): array
    {
        $nas = $this->getNas();
        $nasName = $nas?->nasname ?? 'unknown';

        if ($this->isDryRun()) {
            return [
                'success' => true,
                'latency_ms' => 0.1,
                'message' => sprintf('[DRY_RUN] Cisco NETCONF/SSH probe simulated for %s', $nasName),
                'version' => 'Cisco IOS-XE',
            ];
        }

        $start = microtime(true);
        try {
            $result = $this->executeSshCommand('show version | include Cisco IOS');
            $duration = (microtime(true) - $start) * 1000;

            if ($result['success'] && str_contains($result['output'], 'Cisco IOS')) {
                return [
                    'success' => true,
                    'latency_ms' => round($duration, 2),
                    'message' => 'Cisco IOS-XE BNG connection verified.',
                    'version' => 'Cisco IOS-XE',
                    'output' => trim($result['output']),
                ];
            }

            throw new \RuntimeException('SSH probe failed: ' . $result['error']);
        } catch (\Throwable $e) {
            $duration = (microtime(true) - $start) * 1000;
            Log::error('Cisco testConnection failed: ' . $e->getMessage(), ['nas' => $nasName]);
            return [
                'success' => false,
                'latency_ms' => round($duration, 2),
                'message' => 'Connection failed: ' . $e->getMessage(),
                'version' => 'Cisco IOS-XE',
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

    protected function parseRateToBps(string $rate): int
    {
        $rate = strtoupper(trim($rate));
        if (str_ends_with($rate, 'M')) {
            return ((int) substr($rate, 0, -1)) * 1_000_000;
        }
        if (str_ends_with($rate, 'K')) {
            return ((int) substr($rate, 0, -1)) * 1_000;
        }
        return (int) $rate;
    }
}