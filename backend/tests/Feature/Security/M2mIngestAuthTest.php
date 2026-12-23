<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Services\ClickHouse\ClickHouseService;
use Illuminate\Support\Facades\Config;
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
                    'X-Machine-Token' => 'any-token',
                ]);
            $resp->assertStatus(503);
        }

        Config::set('services.m2m_ingest.secret', '   ');
        $this->withServerVariables(['REMOTE_ADDR' => '10.250.1.99'])
            ->postJson('/api/v1/sip/release-reservation', ['call_id' => 'c1'], [
                'X-Machine-Token' => '   ',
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

            // 2. Wrong X-Machine-Token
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

        foreach ([time() - 301, time() + 301] as $badTs) {
            $headers = array_merge(
                ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                $this->m2mHmacHeaders($rawBody, $badTs)
            );
            $this->call('POST', '/api/v1/sip/release-reservation', [], [], [], array_merge(['REMOTE_ADDR' => '10.250.3.1'], $this->transformHeadersToServerVars($headers)), $rawBody)
                ->assertStatus(401);
        }

        $nonNumericHeaders = array_merge(['REMOTE_ADDR' => '10.250.3.2'], $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'X-Ingest-Timestamp' => 'not-a-timestamp',
            'X-Ingest-Signature' => str_repeat('b', 64),
        ]));
        $this->call('POST', '/api/v1/sip/release-reservation', [], [], [], $nonNumericHeaders, $rawBody)
            ->assertStatus(401);
    }

    public function test_valid_machine_token_and_valid_hmac_authenticate_cleanly(): void
    {
        // 1. Valid X-Machine-Token
        $this->withServerVariables(['REMOTE_ADDR' => '10.250.4.1'])
            ->postJson('/api/v1/sip/release-reservation', [
                'call_id' => 'CALL-TOKEN-AUTH-001',
            ], $this->m2mTokenHeaders())->assertStatus(200);

        // 2. Valid HMAC-SHA256 signature
        $rawBody = json_encode(['call_id' => 'CALL-HMAC-AUTH-002'], JSON_THROW_ON_ERROR);
        $headers = array_merge(
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            $this->m2mHmacHeaders($rawBody)
        );
        $serverVars = array_merge(['REMOTE_ADDR' => '10.250.4.2'], $this->transformHeadersToServerVars($headers));
        $this->call('POST', '/api/v1/sip/release-reservation', [], [], [], $serverVars, $rawBody)
            ->assertStatus(200);

        // 3. Tampered body invalidates HMAC signature
        $tamperedBody = json_encode(['call_id' => 'CALL-TAMPERED-003'], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/sip/release-reservation', [], [], [], $serverVars, $tamperedBody)
            ->assertStatus(401);

        // 4. Valid HMAC works on ingest route (ClickHouse stubbed)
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
            $this->m2mHmacHeaders($ipdrBody)
        );
        $this->call('POST', '/api/v1/ipdr/ingest', [], [], [], array_merge(['REMOTE_ADDR' => '10.250.4.3'], $this->transformHeadersToServerVars($ipdrHeaders)), $ipdrBody)
            ->assertStatus(202)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('count', 1);
    }
}
