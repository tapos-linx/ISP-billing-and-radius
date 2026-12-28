<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Services\ClickHouse\ClickHouseService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Redis;
use Tests\Support\AuthenticatesM2mRequests;
use Tests\TestCase;

/**
 * Verifies fail-closed M2M authentication (`auth.m2m` / AuthenticateMachineIngest)
 * across all 13 telemetry, ingest, signaling, and hotspot NAS callback routes.
 */
class M2mIngestAuthTest extends TestCase
{
    use AuthenticatesM2mRequests;

    /**
     * All 13 M2M routes guarded by `auth.m2m`.
     *
     * @return array<int, array{0: string, 1: array<string, mixed>}>
     */
    private function allM2mEndpoints(): array
    {
        return [
            ['/api/v1/anycast/nodes/test-node/health', []],
            ['/api/v1/cpe/alarms/event', []],
            ['/api/v1/enterprise/circuits/00000000-0000-0000-0000-000000000001/samples', []],
            ['/api/v1/hotspot/vouchers/auth-verify', []],
            ['/api/v1/hotspot/vouchers/TESTCODE/consume', []],
            ['/api/v1/ipdr/ingest', []],
            ['/api/v1/netflow/ingest', []],
            ['/api/v1/network/bgp/peers/00000000-0000-0000-0000-000000000001/telemetry', []],
            ['/api/v1/network/dns/evaluate', []],
            ['/api/v1/sip/authorize-invite', []],
            ['/api/v1/sip/process-bye', []],
            ['/api/v1/sip/release-reservation', []],
            ['/api/v1/voip/cdrs', []],
        ];
    }

    public function test_unconfigured_secret_fails_closed_on_all_13_routes(): void
    {
        Config::set('services.m2m_ingest.secret', null);

        foreach ($this->allM2mEndpoints() as $idx => [$uri, $payload]) {
            $resp = $this->withServerVariables(['REMOTE_ADDR' => '10.250.1.'.($idx + 1)])
                ->postJson($uri, $payload, [
                    'X-Machine-Nonce' => bin2hex(random_bytes(16)),
                    'X-Device-Identifier' => 'test-device-001',
                ]);
            $resp->assertStatus(503);
        }

        Config::set('services.m2m_ingest.secret', '   ');
        $this->withServerVariables(['REMOTE_ADDR' => '10.250.1.99'])
            ->postJson('/api/v1/sip/release-reservation', ['call_id' => 'c1'], [
                'X-Machine-Nonce' => bin2hex(random_bytes(16)),
                'X-Device-Identifier' => 'test-device-001',
            ])->assertStatus(503);
    }

    public function test_missing_or_invalid_credentials_return_401_on_all_13_routes(): void
    {
        $secret = $this->configureM2mSecret();

        foreach ($this->allM2mEndpoints() as $idx => [$uri, $payload]) {
            $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
            $ip = '10.250.2.'.($idx + 1);

            // 1. No credentials
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson($uri, $payload)
                ->assertStatus(401);

            // 2. Wrong X-Machine-Token (now rejected)
            $badTokenResp = $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson($uri, $payload, [
                    'X-Machine-Token' => 'wrong-token-value',
                ]);
            $badTokenResp->assertStatus(401);
            $this->assertStringNotContainsString($secret, $badTokenResp->getContent() ?: '');

            // 3. Invalid HMAC signature
            $badSigResp = $this->call(
                'POST',
                $uri,
                [],
                [],
                [],
                array_merge(
                    ['REMOTE_ADDR' => $ip],
                    $this->transformHeadersToServerVars([
                        'Content-Type' => 'application/json',
                        'Accept' => 'application/json',
                        'X-Ingest-Timestamp' => (string) time(),
                        'X-Ingest-Signature' => str_repeat('a', 64),
                        'X-Machine-Nonce' => bin2hex(random_bytes(16)),
                        'X-Device-Identifier' => 'test-device-001',
                    ])
                ),
                $rawBody
            );
            $badSigResp->assertStatus(401);
            $this->assertStringNotContainsString($secret, $badSigResp->getContent() ?: '');
        }
    }

    public function test_expired_future_and_non_numeric_hmac_timestamps_return_401(): void
    {
        $this->configureM2mSecret();
        $rawBody = json_encode(['call_id' => 'replay-test'], JSON_THROW_ON_ERROR);
        $path = 'api/v1/sip/release-reservation';

        Carbon::setTestNow(Carbon::now());
        try {
            $now = Carbon::now()->getTimestamp();

            foreach ([$now - 301, $now + 301] as $badTs) {
                $headers = array_merge(
                    ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                    $this->m2mHmacHeaders($rawBody, $badTs, null, $path)
                );
                $this->call('POST', '/api/v1/sip/release-reservation', [], [], [], array_merge(['REMOTE_ADDR' => '10.250.3.1'], $this->transformHeadersToServerVars($headers)), $rawBody)
                    ->assertStatus(401);
            }

            $nonNumericHeaders = array_merge(['REMOTE_ADDR' => '10.250.3.2'], $this->transformHeadersToServerVars([
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'X-Ingest-Timestamp' => 'not-a-timestamp',
                'X-Ingest-Signature' => str_repeat('b', 64),
                'X-Machine-Nonce' => bin2hex(random_bytes(16)),
                'X-Device-Identifier' => 'test-device-001',
            ]));
            $this->call('POST', '/api/v1/sip/release-reservation', [], [], [], $nonNumericHeaders, $rawBody)
                ->assertStatus(401);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_valid_hmac_authenticates_cleanly(): void
    {
        // Valid HMAC-SHA256 signature
        $rawBody = json_encode(['call_id' => 'CALL-HMAC-AUTH-002'], JSON_THROW_ON_ERROR);
        $path = 'api/v1/sip/release-reservation';
        $headers = array_merge(
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            $this->m2mHmacHeaders($rawBody, null, null, $path)
        );
        $serverVars = array_merge(['REMOTE_ADDR' => '10.250.4.2'], $this->transformHeadersToServerVars($headers));
        $this->call('POST', '/api/v1/sip/release-reservation', [], [], [], $serverVars, $rawBody)
            ->assertStatus(200);

        // Tampered body invalidates HMAC signature
        $tamperedBody = json_encode(['call_id' => 'CALL-TAMPERED-003'], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/sip/release-reservation', [], [], [], $serverVars, $tamperedBody)
            ->assertStatus(401);

        // Valid HMAC works on ingest route (ClickHouse stubbed)
        $this->mock(ClickHouseService::class, function ($mock): void {
            $mock->shouldReceive('insertIpdrBatch')->once()->andReturnTrue();
        });
        $ipdrBody = json_encode([
            'records' => [[
                'username' => 'm2m_hmac_user',
                'framed_ip' => '100.64.55.10',
                'tenant_id' => 1,
                'event_time' => now()->format('Y-m-d H:i:s'),
                'public_nat_ip' => '103.145.118.10',
                'public_port_start' => 2000,
                'public_port_end' => 2999,
                'input_octets' => 1000,
                'output_octets' => 2000,
                'acct_session_id' => 'SESS_M2M_1',
                'calling_station_id' => 'AA:BB:CC:DD:EE:FF',
            ]],
        ], JSON_THROW_ON_ERROR);
        $ipdrHeaders = array_merge(
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            $this->m2mHmacHeaders($ipdrBody, null, null, 'api/v1/ipdr/ingest')
        );
        $this->call('POST', '/api/v1/ipdr/ingest', [], [], [], array_merge(['REMOTE_ADDR' => '10.250.4.3'], $this->transformHeadersToServerVars($ipdrHeaders)), $ipdrBody)
            ->assertStatus(202)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('count', 1);
    }

    public function test_static_machine_token_rejected_on_state_changing_endpoints(): void
    {
        $this->configureM2mSecret();

        foreach ($this->allM2mEndpoints() as $idx => [$uri, $payload]) {
            $resp = $this->withServerVariables(['REMOTE_ADDR' => '10.250.5.'.($idx + 1)])
                ->postJson($uri, $payload, [
                    'X-Machine-Token' => $this->testM2mSecret,
                ]);
            $resp->assertStatus(401);
        }
    }

    public function test_replay_same_request_100_times_only_first_accepted(): void
    {
        $this->configureM2mSecret();
        $rawBody = json_encode(['call_id' => 'replay-100-test'], JSON_THROW_ON_ERROR);
        $path = 'api/v1/sip/release-reservation';
        $nonce = bin2hex(random_bytes(16));
        $headers = array_merge(
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            $this->m2mHmacHeaders($rawBody, null, null, $path, $nonce)
        );
        $serverVars = array_merge(['REMOTE_ADDR' => '10.250.6.1'], $this->transformHeadersToServerVars($headers));

        // First request should succeed
        $this->call('POST', '/api/v1/sip/release-reservation', [], [], [], $serverVars, $rawBody)
            ->assertStatus(200);

        // Remaining 99 replays should be rejected
        for ($i = 0; $i < 99; $i++) {
            $resp = $this->call('POST', '/api/v1/sip/release-reservation', [], [], [], $serverVars, $rawBody);
            $this->assertTrue(
                in_array($resp->getStatusCode(), [401, 409, 429]),
                'Replay #'.($i + 1).' returned '.$resp->getStatusCode().' instead of 401/409/429'
            );
        }
    }

    public function test_nonce_reuse_rejected_with_fresh_timestamp(): void
    {
        $this->configureM2mSecret();
        $rawBody = json_encode(['call_id' => 'nonce-reuse-test'], JSON_THROW_ON_ERROR);
        $path = 'api/v1/sip/release-reservation';
        $nonce = bin2hex(random_bytes(16));

        // First request with nonce
        $headers1 = array_merge(
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            $this->m2mHmacHeaders($rawBody, time(), null, $path, $nonce)
        );
        $serverVars1 = array_merge(['REMOTE_ADDR' => '10.250.7.1'], $this->transformHeadersToServerVars($headers1));
        $this->call('POST', '/api/v1/sip/release-reservation', [], [], [], $serverVars1, $rawBody)
            ->assertStatus(200);

        // Second request with same nonce but fresh timestamp/signature
        $headers2 = array_merge(
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            $this->m2mHmacHeaders($rawBody, time(), null, $path, $nonce)
        );
        $serverVars2 = array_merge(['REMOTE_ADDR' => '10.250.7.2'], $this->transformHeadersToServerVars($headers2));
        $this->call('POST', '/api/v1/sip/release-reservation', [], [], [], $serverVars2, $rawBody)
            ->assertStatus(401);
    }

    public function test_redis_outage_fails_closed_503(): void
    {
        $this->configureM2mSecret();
        $rawBody = json_encode(['call_id' => 'redis-outage-test'], JSON_THROW_ON_ERROR);
        $path = 'api/v1/sip/release-reservation';
        $nonce = bin2hex(random_bytes(16));
        $headers = array_merge(
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            $this->m2mHmacHeaders($rawBody, null, null, $path, $nonce)
        );
        $serverVars = array_merge(['REMOTE_ADDR' => '10.250.8.1'], $this->transformHeadersToServerVars($headers));

        // Simulate Redis failure by mocking Redis facade
        Redis::shouldReceive('set')
            ->andThrow(new \RuntimeException('Redis connection refused'));

        $this->call('POST', '/api/v1/sip/release-reservation', [], [], [], $serverVars, $rawBody)
            ->assertStatus(503);
    }

    public function test_cross_tenant_request_rejected(): void
    {
        $this->configureM2mSecret();
        $rawBody = json_encode(['call_id' => 'cross-tenant-test', 'tenant_id' => 2], JSON_THROW_ON_ERROR);
        $path = 'api/v1/sip/release-reservation';

        // Sign with device for tenant 1
        $headers = array_merge(
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            $this->m2mHmacHeaders($rawBody, null, null, $path, null, 'tenant-1-device')
        );
        // But change device ID to tenant 2 (signature won't match)
        $headers['X-Device-Identifier'] = 'tenant-2-device';
        $serverVars = array_merge(['REMOTE_ADDR' => '10.250.9.1'], $this->transformHeadersToServerVars($headers));
        $this->call('POST', '/api/v1/sip/release-reservation', [], [], [], $serverVars, $rawBody)
            ->assertStatus(401);
    }

    public function test_deterministic_timestamp_with_carbon_test_now(): void
    {
        $this->configureM2mSecret();
        $rawBody = json_encode(['call_id' => 'carbon-test-now'], JSON_THROW_ON_ERROR);
        $path = 'api/v1/sip/release-reservation';

        // Use Carbon::setTestNow for deterministic testing
        Carbon::setTestNow(Carbon::now());
        $ts = time();
        $nonce = bin2hex(random_bytes(16));
        $headers = array_merge(
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            $this->m2mHmacHeaders($rawBody, $ts, null, $path, $nonce)
        );
        $serverVars = array_merge(['REMOTE_ADDR' => '10.250.10.1'], $this->transformHeadersToServerVars($headers));
        $this->call('POST', '/api/v1/sip/release-reservation', [], [], [], $serverVars, $rawBody)
            ->assertStatus(200);

        Carbon::setTestNow(); // Reset
    }

    public function test_invalid_signature_does_not_write_nonce_key_to_redis(): void
    {
        $this->configureM2mSecret();
        $rawBody = json_encode(['call_id' => 'bad-sig-no-nonce'], JSON_THROW_ON_ERROR);
        $nonce = bin2hex(random_bytes(16));
        $deviceId = 'test-device-001';
        $nonceKey = "m2m_ingest:nonce:{$deviceId}:{$nonce}";

        // Ensure a clean slate for this nonce key
        Redis::del($nonceKey);

        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'X-Ingest-Timestamp' => (string) time(),
            'X-Ingest-Signature' => str_repeat('a', 64),
            'X-Machine-Nonce' => $nonce,
            'X-Device-Identifier' => $deviceId,
        ];
        $serverVars = array_merge(['REMOTE_ADDR' => '10.250.11.1'], $this->transformHeadersToServerVars($headers));
        $this->call('POST', '/api/v1/sip/release-reservation', [], [], [], $serverVars, $rawBody)
            ->assertStatus(401);

        $this->assertNull(Redis::get($nonceKey));
    }
}
