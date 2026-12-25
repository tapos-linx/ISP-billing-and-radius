<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Testing\TestResponse;

trait AuthenticatesM2mRequests
{
    protected string $testM2mSecret = 'test-m2m-ingest-secret-2026';

    protected string $testM2mDeviceId = 'test-device-001';

    protected function configureM2mSecret(?string $secret = null): string
    {
        $resolved = $secret ?? $this->testM2mSecret;
        config(['services.m2m_ingest.secret' => $resolved]);

        return $resolved;
    }

    /**
     * @return array<string, string>
     */
    protected function m2mTokenHeaders(?string $secret = null): array
    {
        $resolved = $this->configureM2mSecret($secret);

        return ['X-Machine-Token' => $resolved];
    }

    /**
     * @return array<string, string>
     */
    protected function m2mHmacHeaders(
        string $rawBody,
        ?int $timestamp = null,
        ?string $secret = null,
        ?string $path = null,
        ?string $nonce = null,
        ?string $deviceId = null,
        ?string $method = null
    ): array {
        $resolved = $this->configureM2mSecret($secret);
        $ts = (string) ($timestamp ?? time());
        $n = $nonce ?? bin2hex(random_bytes(16));
        $dev = $deviceId ?? $this->testM2mDeviceId;
        $p = $path ?? 'api/v1/sip/release-reservation';
        $m = $method ?? 'POST';
        $bodyHash = hash('sha256', $rawBody);
        $message = "{$m}\n{$p}\n{$ts}\n{$n}\n{$dev}\n{$bodyHash}";
        $signature = hash_hmac('sha256', $message, $resolved);

        return [
            'X-Ingest-Timestamp' => $ts,
            'X-Ingest-Signature' => $signature,
            'X-Machine-Nonce' => $n,
            'X-Device-Identifier' => $dev,
        ];
    }

    /**
     * Convenience helper: sign and POST a JSON payload to an M2M-gated route.
     */
    protected function m2mPost(string $uri, array $payload = []): TestResponse
    {
        $rawBody = json_encode($payload);
        if (! is_string($rawBody)) {
            $rawBody = '';
        }
        $parsedPath = parse_url(ltrim($uri, '/'), PHP_URL_PATH);
        $path = is_string($parsedPath) ? $parsedPath : ltrim($uri, '/');
        $headers = $this->m2mHmacHeaders($rawBody, null, null, $path);

        return $this->postJson($uri, $payload, $headers);
    }
}
