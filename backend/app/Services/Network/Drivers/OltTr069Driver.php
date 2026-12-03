<?php

declare(strict_types=1);

namespace App\Services\Network\Drivers;

use App\Contracts\Network\RouterDriverInterface;
use App\Models\Nas;
use App\Models\Subscriber;
use App\Models\Package;
use App\Models\BandwidthProfile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

final class OltTr069Driver implements RouterDriverInterface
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

    private function getGenieAcsClient(): \Illuminate\Http\Client\PendingRequest
    {
        $nas = $this->getNas();
        if (!$nas) {
            throw new \RuntimeException('NAS not set on driver');
        }

        $host = $nas->api_host ?? $nas->nasname;
        $port = $nas->api_port ?? 7557;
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

        return Http::withBasicAuth($username, $password)
            ->timeout(10)
            ->baseUrl("http://{$host}:{$port}");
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

        if ($this->isDryRun()) {
            return [
                'success' => true,
                'message' => sprintf('[DRY_RUN] OLT TR-069/OMCI profile queued for %s', $subscriber->username),
                'data' => ['vendor' => 'olt_tr069', 'dry_run' => true, 'rate_limit' => $rateLimit],
            ];
        }

        try {
            // For GPON/XGS-PON OLT: Configure DBA T-CONT profile via TR-069 or SSH
            [$downStr, $upStr] = explode('/', $rateLimit);
            $downKbps = $this->parseRateToKbps($downStr);
            $upKbps = $this->parseRateToKbps($upStr);

            // Try TR-069 via GenieACS first
            try {
                $client = $this->getGenieAcsClient();
                $deviceId = $context['device_id'] ?? $subscriber->username;

                // Set parameter values on ONT via TR-069
                $params = [
                    'InternetGatewayDevice.LANDevice.1.LANEthernetInterfaceConfig.1.MaxBitRate' => $downKbps * 1000,
                    'InternetGatewayDevice.LANDevice.1.LANEthernetInterfaceConfig.1.MinBitRate' => $upKbps * 1000,
                ];

                $response = $client->post("/devices/{$deviceId}/tasks", [
                    'name' => 'setParameterValues',
                    'parameterValues' => $params,
                ]);

                if ($response->successful()) {
                    return [
                        'success' => true,
                        'message' => 'OLT TR-069 profile applied via GenieACS.',
                        'data' => ['vendor' => 'olt_tr069', 'method' => 'tr069', 'rate_limit' => $rateLimit],
                    ];
                }
            } catch (\Throwable) {
                // Fall through to SSH
            }

            // Fallback to SSH: Configure DBA T-CONT on OLT
            $ontId = $context['ont_id'] ?? $subscriber->username;
            $tcontId = $context['tcont_id'] ?? 1;
            $commands = [
                "configure terminal",
                "ont-lineprofile gpon profile-id 1",
                "tcont {$tcontId} dba-profile DBAPROF_{$package->package_id}",
                "dba-profile DBAPROF_{$package->package_id} type sr fixed {$upKbps} assured {$upKbps} maximum {$downKbps}",
                "quit",
                "interface gpon 0/1",
                "ont {$ontId} lineprofile 1",
                "quit",
                "quit",
                "save",
            ];

            $fullCommand = implode('; ', $commands);
            $result = $this->executeSshCommand($fullCommand);

            if (!$result['success']) {
                throw new \RuntimeException('SSH command failed: ' . $result['error']);
            }

            return [
                'success' => true,
                'message' => 'OLT TR-069/OMCI profile applied via SSH.',
                'data' => ['vendor' => 'olt_tr069', 'method' => 'ssh', 'rate_limit' => $rateLimit],
            ];
        } catch (\Throwable $e) {
            Log::error('OltTr069 pushProfile failed: ' . $e->getMessage(), [
                'subscriber' => $subscriber->username,
                'package' => $package->name,
            ]);
            return [
                'success' => false,
                'message' => 'Failed to push profile: ' . $e->getMessage(),
                'data' => ['vendor' => 'olt_tr069', 'error' => $e->getMessage()],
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
                'message' => sprintf('[DRY_RUN] OLT TR-069/OMCI RFC 5176 PoD disconnect simulated for %s', $username),
                'session_id' => $sessionId,
            ];
        }

        try {
            // Try RADIUS PoD first (if OLT acts as RADIUS client)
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
                    'message' => 'OLT TR-069 active session disconnected via RADIUS PoD.',
                    'session_id' => $sessionId,
                ];
            }

            // Fallback to SSH: deconfigure ONT
            $ontId = $context['ont_id'] ?? $username;
            $command = "configure terminal; interface gpon 0/1; no ont {$ontId}; quit; quit; save";
            $result = $this->executeSshCommand($command);

            if ($result['success']) {
                return [
                    'success' => true,
                    'message' => 'OLT TR-069/OMCI active session disconnected via SSH.',
                    'session_id' => $sessionId,
                ];
            }

            throw new \RuntimeException('SSH command failed: ' . $result['error']);
        } catch (\Throwable $e) {
            Log::error('OltTr069 disconnectSession failed: ' . $e->getMessage(), [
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
        $rxRate = $profile->getUploadRateString() . 'k';
        $txRate = $profile->getDownloadRateString() . 'k';
        $rateLimit = $profile->getMikrotikRateLimit();

        if ($this->isDryRun()) {
            return [
                'success' => true,
                'message' => sprintf('[DRY_RUN] OLT TR-069 CoA DBA-TCONT-Bandwidth-Profile=%s/%s simulated', $rxRate, $txRate),
                'rx_rate' => $rxRate,
                'tx_rate' => $txRate,
            ];
        }

        try {
            // Try TR-069 parameter update
            try {
                $client = $this->getGenieAcsClient();
                $deviceId = $context['device_id'] ?? $subscriber->username;

                $downKbps = $profile->download_kbps;
                $upKbps = $profile->upload_kbps;

                $params = [
                    'InternetGatewayDevice.LANDevice.1.LANEthernetInterfaceConfig.1.MaxBitRate' => $downKbps * 1000,
                    'InternetGatewayDevice.LANDevice.1.LANEthernetInterfaceConfig.1.MinBitRate' => $upKbps * 1000,
                ];

                $response = $client->post("/devices/{$deviceId}/tasks", [
                    'name' => 'setParameterValues',
                    'parameterValues' => $params,
                ]);

                if ($response->successful()) {
                    return [
                        'success' => true,
                        'message' => 'OLT TR-069 bandwidth rate-limit updated via GenieACS.',
                        'rx_rate' => $rxRate,
                        'tx_rate' => $txRate,
                    ];
                }
            } catch (\Throwable) {
                // Fall through to SSH
            }

            // Fallback to SSH: update DBA profile
            $ontId = $context['ont_id'] ?? $subscriber->username;
            $tcontId = $context['tcont_id'] ?? 1;
            $downKbps = $profile->download_kbps;
            $upKbps = $profile->upload_kbps;
            $command = "configure terminal; dba-profile DBAPROF_{$subscriber->username} type sr fixed {$upKbps} assured {$upKbps} maximum {$downKbps}; interface gpon 0/1; ont {$ontId} tcont {$tcontId} dba-profile DBAPROF_{$subscriber->username}; quit; quit; save";
            $result = $this->executeSshCommand($command);

            if ($result['success']) {
                return [
                    'success' => true,
                    'message' => 'OLT TR-069/OMCI bandwidth rate-limit updated via SSH.',
                    'rx_rate' => $rxRate,
                    'tx_rate' => $txRate,
                ];
            }

            throw new \RuntimeException('Failed to update bandwidth');
        } catch (\Throwable $e) {
            Log::error('OltTr069 updateBandwidth failed: ' . $e->getMessage(), [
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
                'message' => sprintf('[DRY_RUN] OLT TR-069/OMCI management handshake simulated for %s', $nasName),
                'version' => 'OMCI/TR-069',
            ];
        }

        $start = microtime(true);
        try {
            // Try GenieACS first
            $client = $this->getGenieAcsClient();
            $response = $client->get('/devices');
            $duration = (microtime(true) - $start) * 1000;

            if ($response->successful()) {
                return [
                    'success' => true,
                    'latency_ms' => round($duration, 2),
                    'message' => 'OLT TR-069/OMCI connection verified via GenieACS.',
                    'version' => 'OMCI/TR-069',
                ];
            }

            // Fallback to SSH
            $result = $this->executeSshCommand('display version | include ZTE|Huawei|VSOL');
            $duration = (microtime(true) - $start) * 1000;

            if ($result['success']) {
                return [
                    'success' => true,
                    'latency_ms' => round($duration, 2),
                    'message' => 'OLT TR-069/OMCI connection verified via SSH.',
                    'version' => 'OMCI/TR-069',
                    'output' => trim($result['output']),
                ];
            }

            throw new \RuntimeException('Both GenieACS and SSH probes failed');
        } catch (\Throwable $e) {
            $duration = (microtime(true) - $start) * 1000;
            Log::error('OltTr069 testConnection failed: ' . $e->getMessage(), ['nas' => $nasName]);
            return [
                'success' => false,
                'latency_ms' => round($duration, 2),
                'message' => 'Connection failed: ' . $e->getMessage(),
                'version' => 'OMCI/TR-069',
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