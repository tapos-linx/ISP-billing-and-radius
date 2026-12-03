<?php

declare(strict_types=1);

namespace App\Services\Network;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NasCircuitBreaker - Redis-backed circuit breaker per NAS IP
 * Prevents queue worker stalls during mass expiry cutoffs when BNG routers are unreachable
 */
class NasCircuitBreaker
{
    public function __construct(
        private readonly int $failureThreshold = 3,
        private readonly int $cooldownSeconds = 300,
        private readonly int $halfOpenMaxRequests = 3,
    ) {}

    /**
     * Check if circuit breaker is OPEN (blocking requests)
     */
    public function isOpen(string $nasIp): bool
    {
        try {
            return (bool) Cache::get($this->openKey($nasIp), false);
        } catch (Throwable) {
            // Fail closed - allow requests if cache is unavailable
            return false;
        }
    }

    /**
     * Check if circuit breaker is HALF_OPEN (testing recovery)
     */
    public function isHalfOpen(string $nasIp): bool
    {
        try {
            return (bool) Cache::get($this->halfOpenKey($nasIp), false);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Record a failure for the given NAS IP
     * Returns true if this failure caused the circuit to OPEN
     */
    public function recordFailure(string $nasIp): bool
    {
        try {
            $failKey = $this->failuresKey($nasIp);
            $failures = ((int) Cache::get($failKey, 0)) + 1;
            Cache::put($failKey, $failures, $this->cooldownSeconds);

            if ($failures >= $this->failureThreshold) {
                Cache::put($this->openKey($nasIp), true, $this->cooldownSeconds);
                Cache::forget($this->halfOpenKey($nasIp));

                Log::warning('Circuit breaker OPENED for NAS', [
                    'nas_ip' => $nasIp,
                    'failures' => $failures,
                    'threshold' => $this->failureThreshold,
                    'cooldown_seconds' => $this->cooldownSeconds,
                ]);

                return true;
            }
        } catch (Throwable $e) {
            // Fail open if cache backend is temporarily unavailable
            Log::error('Circuit breaker recordFailure error: ' . $e->getMessage(), ['nas_ip' => $nasIp]);
        }

        return false;
    }

    /**
     * Record a successful request for the given NAS IP
     * Resets failure count and closes circuit if it was open
     */
    public function recordSuccess(string $nasIp): void
    {
        try {
            // If we were in half-open state and got enough successes, close the circuit
            if ($this->isHalfOpen($nasIp)) {
                $successKey = $this->halfOpenSuccessKey($nasIp);
                $successes = ((int) Cache::get($successKey, 0)) + 1;
                Cache::put($successKey, $successes, $this->cooldownSeconds);

                if ($successes >= $this->halfOpenMaxRequests) {
                    // Enough successes in half-open -> close circuit
                    Cache::forget($this->openKey($nasIp));
                    Cache::forget($this->halfOpenKey($nasIp));
                    Cache::forget($this->halfOpenSuccessKey($nasIp));
                    Cache::forget($this->failuresKey($nasIp));

                    Log::info('Circuit breaker CLOSED after successful recovery', ['nas_ip' => $nasIp]);
                }

                return;
            }

            // Normal success - reset failure count
            Cache::forget($this->failuresKey($nasIp));
            Cache::forget($this->openKey($nasIp));
        } catch (Throwable $e) {
            Log::error('Circuit breaker recordSuccess error: ' . $e->getMessage(), ['nas_ip' => $nasIp]);
        }
    }

    /**
     * Manually transition to half-open state (for testing recovery)
     */
    public function transitionToHalfOpen(string $nasIp): void
    {
        try {
            Cache::put($this->halfOpenKey($nasIp), true, $this->cooldownSeconds);
            Cache::put($this->halfOpenSuccessKey($nasIp), 0, $this->cooldownSeconds);

            Log::info('Circuit breaker transitioned to HALF_OPEN', ['nas_ip' => $nasIp]);
        } catch (Throwable $e) {
            Log::error('Circuit breaker transitionToHalfOpen error: ' . $e->getMessage(), ['nas_ip' => $nasIp]);
        }
    }

    /**
     * Get current failure count for a NAS IP
     */
    public function getFailureCount(string $nasIp): int
    {
        try {
            return (int) Cache::get($this->failuresKey($nasIp), 0);
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Get circuit breaker status for monitoring
     */
    public function getStatus(string $nasIp): array
    {
        try {
            $isOpen = $this->isOpen($nasIp);
            $isHalfOpen = $this->isHalfOpen($nasIp);
            $failures = $this->getFailureCount($nasIp);

            if ($isHalfOpen) {
                $state = 'half_open';
                $successes = (int) Cache::get($this->halfOpenSuccessKey($nasIp), 0);
            } elseif ($isOpen) {
                $state = 'open';
                $successes = 0;
            } else {
                $state = 'closed';
                $successes = 0;
            }

            return [
                'nas_ip' => $nasIp,
                'state' => $state,
                'failure_count' => $failures,
                'failure_threshold' => $this->failureThreshold,
                'cooldown_seconds' => $this->cooldownSeconds,
                'half_open_successes' => $successes,
                'half_open_max_requests' => $this->halfOpenMaxRequests,
            ];
        } catch (Throwable $e) {
            return [
                'nas_ip' => $nasIp,
                'state' => 'unknown',
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Force open the circuit breaker (for maintenance)
     */
    public function forceOpen(string $nasIp, int $durationSeconds = 3600): void
    {
        try {
            Cache::put($this->openKey($nasIp), true, $durationSeconds);
            Cache::forget($this->halfOpenKey($nasIp));
            Cache::forget($this->failuresKey($nasIp));

            Log::warning('Circuit breaker FORCED OPEN', [
                'nas_ip' => $nasIp,
                'duration_seconds' => $durationSeconds,
            ]);
        } catch (Throwable $e) {
            Log::error('Circuit breaker forceOpen error: ' . $e->getMessage(), ['nas_ip' => $nasIp]);
        }
    }

    /**
     * Force close the circuit breaker
     */
    public function forceClose(string $nasIp): void
    {
        try {
            Cache::forget($this->openKey($nasIp));
            Cache::forget($this->halfOpenKey($nasIp));
            Cache::forget($this->halfOpenSuccessKey($nasIp));
            Cache::forget($this->failuresKey($nasIp));

            Log::info('Circuit breaker FORCED CLOSE', ['nas_ip' => $nasIp]);
        } catch (Throwable $e) {
            Log::error('Circuit breaker forceClose error: ' . $e->getMessage(), ['nas_ip' => $nasIp]);
        }
    }

    private function openKey(string $nasIp): string
    {
        return "nas:circuit_breaker:open:{$nasIp}";
    }

    private function halfOpenKey(string $nasIp): string
    {
        return "nas:circuit_breaker:half_open:{$nasIp}";
    }

    private function halfOpenSuccessKey(string $nasIp): string
    {
        return "nas:circuit_breaker:half_open_successes:{$nasIp}";
    }

    private function failuresKey(string $nasIp): string
    {
        return "nas:circuit_breaker:failures:{$nasIp}";
    }
}