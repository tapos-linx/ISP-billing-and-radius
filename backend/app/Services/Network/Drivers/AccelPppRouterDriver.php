<?php

declare(strict_types=1);

namespace App\Services\Network\Drivers;

use App\Contracts\Network\RouterDriverInterface;
use App\Models\BandwidthProfile;
use App\Models\Nas;
use App\Models\Package;
use App\Models\Subscriber;
use App\Services\Radius\RadiusCoaService;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

final class AccelPppRouterDriver implements RouterDriverInterface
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
        if (! $nas) {
            throw new \RuntimeException('NAS not set on driver');
        }

        $host = $nas->nasname;
        $port = $nas->ssh_port ?? 22;
        $username = $nas->api_username ?? 'admin';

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

        $sshCmd = "ssh -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null -p {$port} {$username}@{$host} '{$command}'";

        $result = Process::run($sshCmd);

        return [
            'success' => $result->successful(),
            'output' => $result->output(),
            'error' => $result->errorOutput(),
        ];
    }

    private function executeAccelCmd(string $command): array
    {
        // Try accel-cmd first, fallback to SSH
        $result = Process::run("accel-cmd {$command}");
        if ($result->successful()) {
            return [
                'success' => true,
                'output' => $result->output(),
                'error' => $result->errorOutput(),
            ];
        }

        // Fallback to SSH
        return $this->executeSshCommand("accel-cmd {$command}");
    }

    public function pushProfile(Subscriber $subscriber, Package $package): array
    {
        $rateLimit = $package->rate_limit;

        if ($this->isDryRun()) {
            return [
                'success' => true,
                'message' => sprintf('[DRY_RUN] Accel-PPP Linux BNG profile queued for %s', $subscriber->username),
                'data' => ['vendor' => 'accel_ppp', 'dry_run' => true, 'rate_limit' => $rateLimit],
            ];
        }

        try {
            // Accel-PPP: Configure shaper/radius attributes via accel-cmd
            [$downStr, $upStr] = explode('/', $rateLimit);
            $downKbps = $this->parseRateToKbps($downStr);
            $upKbps = $this->parseRateToKbps($upStr);

            // Set rate-limit via RADIUS attributes in accel-ppp.conf or accel-cmd
            // For dynamic sessions, we use CoA
            $coaService = app(RadiusCoaService::class);
            $coaService->changeBandwidthForUser($subscriber->username, $rateLimit, $subscriber->subscriber_id);

            return [
                'success' => true,
                'message' => 'Accel-PPP Linux BNG subscriber profile applied via CoA.',
                'data' => ['vendor' => 'accel_ppp', 'rate_limit' => $rateLimit],
            ];
        } catch (\Throwable $e) {
            Log::error('AccelPPP pushProfile failed: '.$e->getMessage(), [
                'subscriber' => $subscriber->username,
                'package' => $package->name,
            ]);

            return [
                'success' => false,
                'message' => 'Failed to push profile: '.$e->getMessage(),
                'data' => ['vendor' => 'accel_ppp', 'error' => $e->getMessage()],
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
                'message' => sprintf('[DRY_RUN] Accel-PPP Linux BNG RFC 5176 PoD disconnect simulated for %s', $username),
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
                    'message' => 'Accel-PPP Linux BNG active session disconnected via RADIUS PoD.',
                    'session_id' => $sessionId,
                ];
            }

            // Fallback to accel-cmd terminate
            $result = $this->executeAccelCmd("terminate ifname={$sessionId}");

            if ($result['success']) {
                return [
                    'success' => true,
                    'message' => 'Accel-PPP Linux BNG active session disconnected via accel-cmd terminate.',
                    'session_id' => $sessionId,
                ];
            }

            throw new \RuntimeException('accel-cmd failed: '.$result['error']);
        } catch (\Throwable $e) {
            Log::error('AccelPPP disconnectSession failed: '.$e->getMessage(), [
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
        $rxRate = $profile->getUploadRateString().'k';
        $txRate = $profile->getDownloadRateString().'k';
        $rateLimit = $profile->getMikrotikRateLimit();

        if ($this->isDryRun()) {
            return [
                'success' => true,
                'message' => sprintf('[DRY_RUN] Accel-PPP Linux BNG CoA PPPD-Upstream-Speed-Limit=%s/%s simulated', $rxRate, $txRate),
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
                    'message' => 'Accel-PPP Linux BNG bandwidth rate-limit updated via CoA.',
                    'rx_rate' => $rxRate,
                    'tx_rate' => $txRate,
                ];
            }

            // Fallback: update shaper via accel-cmd (lookup active session in Citus-colocated radacct)
            $sessionId = (string) (DB::table('radacct')
                ->where('tenant_id', $subscriber->tenant_id)
                ->where('subscriber_id', $subscriber->subscriber_id)
                ->whereNull('acctstoptime')
                ->orderByDesc('acctstarttime')
                ->value('nasportid') ?? '');
            if ($sessionId !== '') {
                $result = $this->executeAccelCmd("shaper set ifname={$sessionId} rate-limit={$rateLimit}");
                if ($result['success']) {
                    return [
                        'success' => true,
                        'message' => 'Accel-PPP Linux BNG bandwidth rate-limit updated via accel-cmd.',
                        'rx_rate' => $rxRate,
                        'tx_rate' => $txRate,
                    ];
                }
            }

            throw new \RuntimeException('Failed to update bandwidth');
        } catch (\Throwable $e) {
            Log::error('AccelPPP updateBandwidth failed: '.$e->getMessage(), [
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
                'message' => sprintf('[DRY_RUN] Accel-PPP Linux BNG management handshake simulated for %s', $nasName),
                'version' => 'Accel-PPP 1.12',
            ];
        }

        $start = microtime(true);
        try {
            // Try local accel-cmd first
            $result = Process::run('accel-cmd show version');
            $duration = (microtime(true) - $start) * 1000;

            if ($result->successful() && str_contains($result->output(), 'Accel-PPP')) {
                return [
                    'success' => true,
                    'latency_ms' => round($duration, 2),
                    'message' => 'Accel-PPP Linux BNG connection verified (local).',
                    'version' => 'Accel-PPP 1.12',
                    'output' => trim($result->output()),
                ];
            }

            // Fallback to SSH
            $result = $this->executeSshCommand('accel-cmd show version');
            $duration = (microtime(true) - $start) * 1000;

            if ($result['success'] && str_contains($result['output'], 'Accel-PPP')) {
                return [
                    'success' => true,
                    'latency_ms' => round($duration, 2),
                    'message' => 'Accel-PPP Linux BNG connection verified (SSH).',
                    'version' => 'Accel-PPP 1.12',
                    'output' => trim($result['output']),
                ];
            }

            throw new \RuntimeException('accel-cmd probe failed');
        } catch (\Throwable $e) {
            $duration = (microtime(true) - $start) * 1000;
            Log::error('AccelPPP testConnection failed: '.$e->getMessage(), ['nas' => $nasName]);

            return [
                'success' => false,
                'latency_ms' => round($duration, 2),
                'message' => 'Connection failed: '.$e->getMessage(),
                'version' => 'Accel-PPP 1.12',
            ];
        }
    }

    public function withNas(Nas $nas): self
    {
        $this->setNas($nas);

        return $this;
    }

    protected function parseRateToKbps(string $rate): int
    {
        $rate = strtoupper(trim($rate));
        if (str_ends_with($rate, 'M')) {
            return ((int) substr($rate, 0, -1)) * 1000;
        }
        if (str_ends_with($rate, 'K')) {
            return (int) substr($rate, 0, -1);
        }

        return (int) $rate;
    }
}
