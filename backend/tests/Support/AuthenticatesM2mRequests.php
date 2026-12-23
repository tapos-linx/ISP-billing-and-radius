<?php

declare(strict_types=1);

namespace Tests\Support;

trait AuthenticatesM2mRequests
{
    protected string $testM2mSecret = 'test-m2m-ingest-secret-2026';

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
    protected function m2mHmacHeaders(string $rawBody, ?int $timestamp = null, ?string $secret = null): array
    {
        $resolved = $this->configureM2mSecret($secret);
        $ts = (string) ($timestamp ?? time());
        $signature = hash_hmac('sha256', $ts.'.'.$rawBody, $resolved);

        return [
            'X-Ingest-Timestamp' => $ts,
            'X-Ingest-Signature' => $signature,
        ];
    }
}
