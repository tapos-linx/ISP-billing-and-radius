<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fail-closed machine-to-machine (M2M) authentication for telemetry, ingest,
 * signaling, and hotspot NAS callback endpoints.
 *
 * Accepts either:
 *  - HMAC-SHA256: `X-Ingest-Timestamp` (within ±300s) + `X-Ingest-Signature`
 *    matching `hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret)`.
 *  - Machine token: `X-Machine-Token` matching `$secret` in constant time.
 */
class AuthenticateMachineIngest
{
    private const MAX_DRIFT_SECONDS = 300;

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

        // Option A: HMAC-SHA256 with replay window (±300s)
        $timestampHeader = $request->header('X-Ingest-Timestamp');
        $signatureHeader = $request->header('X-Ingest-Signature');

        if (is_string($timestampHeader) && $timestampHeader !== '' && is_string($signatureHeader) && $signatureHeader !== '') {
            if (! ctype_digit($timestampHeader)) {
                return $this->unauthorized($request, 'invalid_timestamp');
            }

            $timestamp = (int) $timestampHeader;
            if (abs(time() - $timestamp) > self::MAX_DRIFT_SECONDS) {
                return $this->unauthorized($request, 'expired_timestamp');
            }

            $expected = hash_hmac('sha256', $timestampHeader.'.'.$request->getContent(), $secret);
            if (hash_equals($expected, trim($signatureHeader))) {
                return $next($request);
            }

            return $this->unauthorized($request, 'invalid_signature');
        }

        // Option B: Constant-time shared machine token header
        $machineToken = $request->header('X-Machine-Token');
        if (is_string($machineToken) && $machineToken !== '') {
            if (hash_equals($secret, trim($machineToken))) {
                return $next($request);
            }

            return $this->unauthorized($request, 'invalid_token');
        }

        return $this->unauthorized($request, 'missing_credentials');
    }

    private function unauthorized(Request $request, string $reason): Response
    {
        Log::warning('M2M ingest rejected', [
            'path' => $request->path(),
            'reason' => $reason,
        ]);

        return response()->json([
            'error' => 'Unauthorized machine ingest request.',
        ], Response::HTTP_UNAUTHORIZED);
    }
}
