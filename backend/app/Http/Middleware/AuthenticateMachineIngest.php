<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fail-closed machine-to-machine (M2M) authentication for telemetry, ingest,
 * signaling, and hotspot NAS callback endpoints.
 *
 * Requires HMAC-SHA256 signature with replay protection via cryptographic nonce.
 *
 * Accepted headers:
 *   X-Ingest-Timestamp: Unix timestamp (within ±300s)
 *   X-Ingest-Signature: HMAC-SHA256 binding method, path, timestamp, nonce, device, body
 *   X-Machine-Nonce: Cryptographic nonce (minimum 16 characters)
 *   X-Device-Identifier: Tenant/device identifier binding
 *
 * Bare X-Machine-Token is rejected on all M2M routes (no static-token bypass).
 */
class AuthenticateMachineIngest
{
    private const MAX_DRIFT_SECONDS = 300;

    private const NONCE_MIN_LENGTH = 16;

    private const NONCE_TTL_SECONDS = 600;

    public function handle(Request $request, Closure $next): Response
    {
        $configured = config('services.m2m_ingest.secret');
        $secret = is_string($configured) ? trim($configured) : '';

        if ($secret === '') {
            Log::warning('M2M ingest rejected: services.m2m_ingest.secret is not configured', [
                'path' => $request->path(),
            ]);

            return response()->json([
                'error' => 'Machine ingest authentication is not configured.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        // Reject bare X-Machine-Token (no static-token bypass for M2M routes)
        $machineToken = $request->header('X-Machine-Token');
        if (is_string($machineToken) && $machineToken !== '') {
            Log::warning('M2M ingest rejected: static X-Machine-Token not allowed', [
                'path' => $request->path(),
            ]);

            return response()->json([
                'error' => 'Unauthorized machine ingest request.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        // 1. Nonce validation (minimum entropy/length)
        $nonce = trim((string) $request->header('X-Machine-Nonce', ''));
        if ($nonce === '' || strlen($nonce) < self::NONCE_MIN_LENGTH) {
            Log::warning('M2M ingest rejected: invalid nonce', [
                'path' => $request->path(),
                'nonce_len' => strlen($nonce),
            ]);

            return response()->json([
                'error' => 'Unauthorized machine ingest request.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        // 2. Tenant/device identifier binding
        $deviceId = trim((string) $request->header('X-Device-Identifier', ''));
        if ($deviceId === '') {
            $deviceId = 'default';
        }

        // 3. Timestamp validation BEFORE Redis nonce registration (prevents pre-auth Redis nonce exhaustion)
        $timestampHeader = $request->header('X-Ingest-Timestamp');
        if (! is_string($timestampHeader) || $timestampHeader === '' || ! ctype_digit($timestampHeader)) {
            Log::warning('M2M ingest rejected: invalid timestamp', [
                'path' => $request->path(),
            ]);

            return response()->json([
                'error' => 'Unauthorized machine ingest request.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $timestamp = (int) $timestampHeader;
        $now = (int) now()->timestamp;
        if (abs($now - $timestamp) > self::MAX_DRIFT_SECONDS) {
            Log::warning('M2M ingest rejected: expired or future timestamp', [
                'path' => $request->path(),
                'timestamp' => $timestamp,
                'now' => $now,
            ]);

            return response()->json([
                'error' => 'Unauthorized machine ingest request.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        // 4. HMAC-SHA256 signature validation BEFORE Redis nonce registration (prevents pre-auth Redis nonce exhaustion)
        $signatureHeader = $request->header('X-Ingest-Signature');
        if (! is_string($signatureHeader) || $signatureHeader === '') {
            Log::warning('M2M ingest rejected: missing signature', [
                'path' => $request->path(),
            ]);

            return response()->json([
                'error' => 'Unauthorized machine ingest request.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $method = $request->method();
        $path = $request->path();
        $body = $request->getContent();
        $bodyHash = hash('sha256', $body);

        $message = $method."\n".$path."\n".$timestamp."\n".$nonce."\n".$deviceId."\n".$bodyHash;
        $expected = hash_hmac('sha256', $message, $secret);

        if (! hash_equals($expected, trim($signatureHeader))) {
            Log::warning('M2M ingest rejected: invalid signature', [
                'path' => $request->path(),
            ]);

            return response()->json([
                'error' => 'Unauthorized machine ingest request.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        // 5. Atomic nonce registration in Redis (scoped by tenant/device + nonce)
        // Fail closed: if Redis throws, return 503 (never bypass replay protection)
        $nonceKey = "m2m_ingest:nonce:{$deviceId}:{$nonce}";
        try {
            $acquired = Redis::set($nonceKey, '1', 'EX', self::NONCE_TTL_SECONDS, 'NX');
            if (! $acquired) {
                Log::warning('M2M ingest rejected: nonce replay detected', [
                    'path' => $request->path(),
                    'nonce' => $nonce,
                    'device' => $deviceId,
                ]);

                return response()->json([
                    'error' => 'Replay detected: nonce already used',
                ], Response::HTTP_UNAUTHORIZED);
            }
        } catch (\Throwable $e) {
            Log::error('M2M ingest nonce registration failed: '.$e->getMessage());

            return response()->json([
                'error' => 'Machine ingest replay protection service temporarily unavailable.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $next($request);
    }
}
