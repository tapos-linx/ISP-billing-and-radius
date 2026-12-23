<?php

declare(strict_types=1);

namespace App\Services\Radius;

use App\Models\BandwidthProfile;
use App\Models\Nas;
use App\Models\Subscriber;
use App\Services\Audit\BillingAuditService;
use App\Services\Metrics\PrometheusMetricsService;
use App\Services\Network\NasCircuitBreaker;
use App\Services\Network\RouterDriverFactory;
use App\Services\Network\TimeoutAndRetryPolicy;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\PreAuthTenantResolver;
use App\Services\Tenant\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

/**
 * Phase 4 Instrumented CoA Service:
 * Dispatches RFC 5176 Change-of-Authorization (CoA) and Disconnect-Request (PoD)
 * packets over UDP port 3799 (<500ms SLA target).
 * Records real-time Prometheus latency & success/failure metrics.
 * Dead-letters failed attempts to `failed_coa_jobs` table.
 * Phase 3: Per-vendor timeout/retry policy + automatic fallback pipeline.
 */
class RadiusCoaService
{
    private const DEFAULT_COA_PORT = 3799;

    public function __construct(
        private readonly ?PrometheusMetricsService $metricsService = null
    ) {}

    private function getMetrics(): PrometheusMetricsService
    {
        return $this->metricsService ?? app(PrometheusMetricsService::class);
    }

    /**
     * Terminate an active subscriber session by username using default NAS configuration.
     */
    public function disconnect(string $username, ?string $subscriberId = null): bool
    {
        [$nasIp, $secret, $coaPort] = $this->resolveDefaultNas();

        return $this->disconnectSession(
            username: $username,
            nasIp: $nasIp,
            secret: $secret,
            coaPort: $coaPort,
            subscriberId: $subscriberId
        );
    }

    /**
     * Dynamically change active subscriber rate limit using default NAS configuration.
     */
    public function changeBandwidthForUser(string $username, string $rateLimit, ?string $subscriberId = null): bool
    {
        [$nasIp, $secret, $coaPort] = $this->resolveDefaultNas();

        return $this->changeBandwidth(
            username: $username,
            nasIp: $nasIp,
            secret: $secret,
            rateLimit: $rateLimit,
            coaPort: $coaPort,
            subscriberId: $subscriberId
        );
    }

    /**
     * @return array{0: string, 1: string, 2: int}
     */
    private function resolveDefaultNAS(): array
    {
        $tenantId = app(TenantContext::class)->getTenantId();
        if ($tenantId !== null && $tenantId > 0) {
            $nas = DB::transaction(function () use ($tenantId): ?object {
                PostgresTenantGuc::set($tenantId);

                return DB::table('nas')->where('tenant_id', $tenantId)->first();
            });
        } else {
            $nas = DB::table('nas')->first();
        }
        $nasIp = $nas ? (string) ($nas->nasname ?? '127.0.0.1') : '127.0.0.1';

        // MIKROTIK_MOCK_MODE short-circuits before the P0-04 fail-closed check:
        // the CoA transport is a stub in mock mode, so a missing NAS secret is
        // not an operational credential exposure (see sendRadclient's gate).
        if (config('mikrotik.mock', true)) {
            $coaPort = $nas && isset($nas->coa_port) ? (int) $nas->coa_port : self::DEFAULT_COA_PORT;

            return [$nasIp, 'mock_mode_no_radius_secret', $coaPort];
        }

        $secret = '';
        if (file_exists('/run/secrets/radius_secret')) {
            $secret = trim((string) file_get_contents('/run/secrets/radius_secret'));
        }
        if ($secret === '') {
            $secret = $nas ? (string) ($nas->secret ?? '') : '';
        }
        // P0-04: Fail closed — never operate RADIUS with an empty/default/placeholder secret.
        if ($secret === '' || $secret === 'insecure_default_secret' || $secret === '${RADIUS_SECRET}') {
            throw new RuntimeException(
                'P0-04 CRITICAL SECURITY VIOLATION: RADIUS NAS secret is empty, default, or unset. '
                .'Set RADIUS_SECRET (or /run/secrets/radius_secret) and a unique secret per NAS before issuing CoA/PoD.'
            );
        }

        $coaPort = $nas && isset($nas->coa_port) ? (int) $nas->coa_port : self::DEFAULT_COA_PORT;

        return [$nasIp, $secret, $coaPort];
    }

    /**
     * Terminate an active subscriber PPPoE session (PoD).
     * Implements automatic fallback: RFC 5176 UDP PoD -> vendor-specific SSH/CLI/API
     */
    public function disconnectSession(
        string $username,
        string $nasIp,
        string $secret,
        ?string $acctSessionId = null,
        int $coaPort = self::DEFAULT_COA_PORT,
        ?string $subscriberId = null
    ): bool {
        $payload = "User-Name = \"{$username}\"\n";
        if ($acctSessionId !== null && $acctSessionId !== '') {
            $payload .= "Acct-Session-Id = \"{$acctSessionId}\"\n";
        }

        // Load NAS model for vendor config (tenant-scoped via Citus SET LOCAL when resolved)
        $nasModel = $this->findNasByIp($nasIp, $subscriberId);
        $policy = $nasModel ? TimeoutAndRetryPolicy::fromNas($nasModel) : new TimeoutAndRetryPolicy(
            coaTimeout: 2, coaRetries: 1, sshTimeout: 10, apiTimeout: 10,
            netconfTimeout: 15, tr069Timeout: 15, enableFallback: true
        );

        $circuitBreaker = app(NasCircuitBreaker::class);
        $coaError = null;
        $attemptLog = [];

        // Step 1: Try RFC 5176 UDP PoD (if circuit breaker allows)
        if (! $circuitBreaker->isOpen($nasIp)) {
            try {
                $sent = $this->sendRadclient($nasIp, $coaPort, 'disconnect', $secret, $payload, $policy);
                if ($sent) {
                    $circuitBreaker->recordSuccess($nasIp);
                    $this->logAudit($username, $nasIp, 'disconnect', 'radius_pod', true, $attemptLog);

                    return true;
                }
                $coaError = "RADIUS disconnect NAK or unsuccessful response from {$nasIp}:{$coaPort}";
                $circuitBreaker->recordFailure($nasIp);
                $attemptLog[] = ['step' => 'radius_pod', 'success' => false, 'error' => $coaError];
            } catch (Throwable $e) {
                $coaError = $e->getMessage();
                $circuitBreaker->recordFailure($nasIp);
                $attemptLog[] = ['step' => 'radius_pod', 'success' => false, 'error' => $coaError];
                Log::warning('RadiusCoaService disconnect failed: '.$coaError, [
                    'username' => $username,
                    'nasIp' => $nasIp,
                ]);
            }
        } else {
            $coaError = "Circuit breaker open for NAS {$nasIp}; skipping UDP PoD";
            $attemptLog[] = ['step' => 'radius_pod', 'success' => false, 'error' => $coaError, 'skipped' => true];
            Log::warning($coaError, ['username' => $username, 'nasIp' => $nasIp]);
        }

        // Step 2: Automatic fallback to vendor-specific control plane (SSH/NETCONF/API)
        if ($policy->enableFallback && $nasModel !== null) {
            try {
                $subscriber = $subscriberId !== null
                    ? Subscriber::query()->where('subscriber_id', $subscriberId)->first()
                    : Subscriber::query()->where('username', $username)->first();

                if ($subscriber === null) {
                    $subscriber = new Subscriber(['username' => $username]);
                }

                $driver = app(RouterDriverFactory::class)->makeForNas($nasModel);
                $context = [
                    'username' => $username,
                    'nas_ip' => $nasIp,
                    'secret' => $secret,
                    'coa_port' => $coaPort,
                    'session_id' => $acctSessionId,
                ];
                $fallbackResult = $driver->disconnectSession($acctSessionId ?? 'unknown', $context);

                if (($fallbackResult['success'] ?? false) === true) {
                    Log::info('RadiusCoaService control-plane fallback succeeded', [
                        'username' => $username,
                        'nasIp' => $nasIp,
                        'vendor' => $nasModel->getDriverVendorType(),
                    ]);
                    $attemptLog[] = ['step' => 'vendor_fallback', 'success' => true, 'vendor' => $nasModel->getDriverVendorType()];
                    $this->logAudit($username, $nasIp, 'disconnect', 'vendor_fallback', true, $attemptLog);

                    return true;
                }

                $attemptLog[] = ['step' => 'vendor_fallback', 'success' => false, 'vendor' => $nasModel->getDriverVendorType(), 'error' => $fallbackResult['message'] ?? 'Unknown error'];
            } catch (Throwable $fallbackEx) {
                $coaError .= ' | Fallback failed: '.$fallbackEx->getMessage();
                $attemptLog[] = ['step' => 'vendor_fallback', 'success' => false, 'error' => $fallbackEx->getMessage()];
            }
        }

        // All attempts failed
        if ($subscriberId !== null) {
            $this->recordDeadLetter($subscriberId, $username, $nasIp, 'disconnect', $coaError);
        }
        $this->logAudit($username, $nasIp, 'disconnect', 'all_failed', false, $attemptLog);

        return false;
    }

    /**
     * Dynamically resize active PPPoE bandwidth without dropping the session (CoA).
     * Implements automatic fallback: RFC 5176 UDP CoA -> vendor-specific SSH/CLI/API
     */
    public function changeBandwidth(
        string $username,
        string $nasIp,
        string $secret,
        string $rateLimit,
        ?string $acctSessionId = null,
        int $coaPort = self::DEFAULT_COA_PORT,
        ?string $subscriberId = null
    ): bool {
        $payload = "User-Name = \"{$username}\"\n";
        if ($acctSessionId !== null && $acctSessionId !== '') {
            $payload .= "Acct-Session-Id = \"{$acctSessionId}\"\n";
        }
        $payload .= "Mikrotik-Rate-Limit = \"{$rateLimit}\"\n";

        // Load NAS model for vendor config (tenant-scoped via Citus SET LOCAL when resolved)
        $nasModel = $this->findNasByIp($nasIp, $subscriberId);
        $policy = $nasModel ? TimeoutAndRetryPolicy::fromNas($nasModel) : new TimeoutAndRetryPolicy(
            coaTimeout: 2, coaRetries: 1, sshTimeout: 10, apiTimeout: 10,
            netconfTimeout: 15, tr069Timeout: 15, enableFallback: true
        );

        $circuitBreaker = app(NasCircuitBreaker::class);
        $coaError = null;
        $attemptLog = [];

        // Step 1: Try RFC 5176 UDP CoA (if circuit breaker allows)
        if (! $circuitBreaker->isOpen($nasIp)) {
            try {
                $sent = $this->sendRadclient($nasIp, $coaPort, 'coa', $secret, $payload, $policy);
                if ($sent) {
                    $circuitBreaker->recordSuccess($nasIp);
                    $this->logAudit($username, $nasIp, 'coa', 'radius_coa', true, $attemptLog);

                    return true;
                }
                $coaError = "RADIUS CoA NAK or unsuccessful response from {$nasIp}:{$coaPort}";
                $circuitBreaker->recordFailure($nasIp);
                $attemptLog[] = ['step' => 'radius_coa', 'success' => false, 'error' => $coaError];
            } catch (Throwable $e) {
                $coaError = $e->getMessage();
                $circuitBreaker->recordFailure($nasIp);
                $attemptLog[] = ['step' => 'radius_coa', 'success' => false, 'error' => $coaError];
                Log::warning('RadiusCoaService changeBandwidth failed: '.$e->getMessage(), [
                    'username' => $username,
                    'nasIp' => $nasIp,
                ]);
            }
        } else {
            $coaError = "Circuit breaker open for NAS {$nasIp}; skipping UDP CoA";
            $attemptLog[] = ['step' => 'radius_coa', 'success' => false, 'error' => $coaError, 'skipped' => true];
            Log::warning($coaError, ['username' => $username, 'nasIp' => $nasIp]);
        }

        // Step 2: Automatic fallback to vendor-specific control plane
        if ($policy->enableFallback && $nasModel !== null) {
            try {
                $subscriber = $subscriberId !== null
                    ? Subscriber::query()->where('subscriber_id', $subscriberId)->first()
                    : Subscriber::query()->where('username', $username)->first();

                if ($subscriber === null) {
                    $subscriber = new Subscriber(['username' => $username]);
                }

                // Get the bandwidth profile for the subscriber
                $bandwidthProfile = null;
                if ($subscriber->bandwidth_profile) {
                    $bandwidthProfile = BandwidthProfile::query()
                        ->where('profile_id', $subscriber->bandwidth_profile)
                        ->first();
                }

                if (! $bandwidthProfile) {
                    // Create a temporary profile from rateLimit
                    [$downStr, $upStr] = explode('/', $rateLimit);
                    $downKbps = $this->parseRateToKbps($downStr);
                    $upKbps = $this->parseRateToKbps($upStr);
                    $bandwidthProfile = new BandwidthProfile([
                        'name' => 'temp_'.$rateLimit,
                        'download_kbps' => $downKbps,
                        'upload_kbps' => $upKbps,
                    ]);
                }

                $driver = app(RouterDriverFactory::class)->makeForNas($nasModel);
                $context = [
                    'username' => $username,
                    'nas_ip' => $nasIp,
                    'secret' => $secret,
                    'coa_port' => $coaPort,
                    'session_id' => $acctSessionId,
                    'rate_limit' => $rateLimit,
                ];
                $fallbackResult = $driver->updateBandwidth($subscriber, $bandwidthProfile);

                if (($fallbackResult['success'] ?? false) === true) {
                    Log::info('RadiusCoaService control-plane fallback (bandwidth) succeeded', [
                        'username' => $username,
                        'nasIp' => $nasIp,
                        'vendor' => $nasModel->getDriverVendorType(),
                    ]);
                    $attemptLog[] = ['step' => 'vendor_fallback', 'success' => true, 'vendor' => $nasModel->getDriverVendorType()];
                    $this->logAudit($username, $nasIp, 'coa', 'vendor_fallback', true, $attemptLog);

                    return true;
                }

                $attemptLog[] = ['step' => 'vendor_fallback', 'success' => false, 'vendor' => $nasModel->getDriverVendorType(), 'error' => $fallbackResult['message'] ?? 'Unknown error'];
            } catch (Throwable $fallbackEx) {
                $coaError .= ' | Fallback failed: '.$fallbackEx->getMessage();
                $attemptLog[] = ['step' => 'vendor_fallback', 'success' => false, 'error' => $fallbackEx->getMessage()];
            }
        }

        // All attempts failed
        if ($subscriberId !== null) {
            $this->recordDeadLetter($subscriberId, $username, $nasIp, 'coa', $coaError);
        }
        $this->logAudit($username, $nasIp, 'coa', 'all_failed', false, $attemptLog);

        return false;
    }

    /**
     * Legacy / generic CoA or PoD helper.
     */
    public function sendCoaOrPod(
        string $nasIp,
        string $secret,
        string $username,
        string $action = 'disconnect',
        array $attrs = []
    ): bool {
        $payload = "User-Name = \"{$username}\"\n";
        foreach ($attrs as $k => $v) {
            $payload .= "{$k} = \"{$v}\"\n";
        }

        $packetType = $action === 'disconnect' ? 'disconnect' : 'coa';

        return $this->sendRadclient($nasIp, self::DEFAULT_COA_PORT, $packetType, $secret, $payload);
    }

    /**
     * Dead-letter log for unreachable NAS or timeout.
     */
    public function recordDeadLetter(
        string $subscriberId,
        string $username,
        string $nasIp,
        string $action,
        string $reason
    ): void {
        try {
            DB::table('failed_coa_jobs')->insert([
                'subscriber_id' => $subscriberId,
                'username' => $username,
                'nas_ip' => $nasIp,
                'action' => $action,
                'error_reason' => substr($reason, 0, 500),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::error('Failed to record dead-letter CoA: '.$e->getMessage());
        }
    }

    /**
     * Log audit trail for CoA/PoD attempts with fallback details
     */
    private function logAudit(
        string $username,
        string $nasIp,
        string $action,
        string $method,
        bool $success,
        array $attemptLog
    ): void {
        try {
            app(BillingAuditService::class)->logEvent(
                eventType: "radius_{$action}_{$method}",
                entityType: 'radius_session',
                entityId: "{$username}@{$nasIp}",
                actorType: 'system',
                actorId: 'radius_coa_service',
                newState: [
                    'username' => $username,
                    'nas_ip' => $nasIp,
                    'action' => $action,
                    'method' => $method,
                    'success' => $success,
                    'attempts' => $attemptLog,
                ]
            );
        } catch (Throwable $e) {
            Log::error('Failed to log CoA audit: '.$e->getMessage());
        }
    }

    private function sendRadclient(
        string $nasIp,
        int $coaPort,
        string $packetType,
        string $secret,
        string $attributes,
        ?TimeoutAndRetryPolicy $policy = null
    ): bool {
        $target = "{$nasIp}:{$coaPort}";
        $radclientBin = config('radius.radclient_bin', 'radclient');

        // MIKROTIK_MOCK_MODE (and test/e2e environments without a live
        // RADIUS server): simulate the radclient transport instead of
        // executing the external binary. Executing it in mock mode aborts
        // the enclosing DB transaction when the binary is unavailable.
        if (config('mikrotik.mock', true)) {
            $this->getMetrics()->recordCoaLatency(0.0, $packetType, true);

            return true;
        }

        $timeout = $policy ? $policy->getTimeout('coa') : 2;
        $retries = $policy ? $policy->getRetries('coa') : 1;

        $start = microtime(true);
        try {
            $result = Process::input($attributes)
                ->timeout($timeout)
                ->run([$radclientBin, '-r', (string) $retries, '-t', (string) $timeout, $target, $packetType, $secret]);

            $duration = microtime(true) - $start;

            if (! $result->successful()) {
                $this->getMetrics()->recordCoaLatency($duration, $packetType, false);
                throw new RuntimeException(
                    "RADIUS {$packetType} failed for {$target}: ".trim($result->errorOutput() ?: $result->output())
                );
            }

            $success = str_contains($result->output(), 'Received Disconnect-ACK')
                || str_contains($result->output(), 'Received CoA-ACK');

            $this->getMetrics()->recordCoaLatency($duration, $packetType, $success);

            return $success;
        } catch (Throwable $e) {
            $duration = microtime(true) - $start;
            $this->getMetrics()->recordCoaLatency($duration, $packetType, false);
            throw $e;
        }
    }

    private function findNasByIp(string $nasIp, ?string $subscriberId = null): ?Nas
    {
        $tenantId = app(TenantContext::class)->getTenantId();
        if (($tenantId === null || $tenantId <= 0) && $subscriberId !== null && $subscriberId !== '') {
            $tenantId = PreAuthTenantResolver::resolveBySubscriber($subscriberId);
        }

        if ($tenantId !== null && $tenantId > 0) {
            return DB::transaction(function () use ($nasIp, $tenantId): ?Nas {
                PostgresTenantGuc::set($tenantId);

                return Nas::query()
                    ->where('nasname', $nasIp)
                    ->where('tenant_id', $tenantId)
                    ->first();
            });
        }

        return Nas::query()->where('nasname', $nasIp)->first();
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
