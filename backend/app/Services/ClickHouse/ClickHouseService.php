<?php

declare(strict_types=1);

namespace App\Services\ClickHouse;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Release 2.0 (Epic 3): ClickHouse Carrier IPDR & High-Velocity Telemetry Service
 */
class ClickHouseService
{
    private string $host;

    private int $port;

    private string $database;

    private string $user;

    private string $password;

    public function __construct()
    {
        $this->host = (string) config('services.clickhouse.host', 'clickhouse');
        $this->port = (int) config('services.clickhouse.port', 8123);
        $this->database = (string) config('services.clickhouse.database', 'isp_telemetry');
        $this->user = (string) config('services.clickhouse.user', 'default');
        $this->password = (string) config('services.clickhouse.password', '');
    }

    public function getBaseUrl(): string
    {
        return sprintf('http://%s:%d', $this->host, $this->port);
    }

    /**
     * Test connection to ClickHouse server
     */
    public function ping(): bool
    {
        try {
            $resp = Http::timeout(3)->get($this->getBaseUrl().'/ping');

            return $resp->successful() && trim($resp->body()) === 'Ok.';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Execute arbitrary ClickHouse query
     */
    public function executeQuery(string $sql, array $params = []): array
    {
        $url = $this->getBaseUrl().'/';
        $fullSql = $sql;
        if (! empty($params)) {
            foreach ($params as $k => $v) {
                $fullSql = str_replace(':'.$k, is_numeric($v) ? (string) $v : "'".addslashes((string) $v)."'", $fullSql);
            }
        }

        try {
            $resp = Http::timeout(10)
                ->withHeaders([
                    'X-ClickHouse-User' => $this->user,
                    'X-ClickHouse-Key' => $this->password,
                ])
                ->withBody($fullSql, 'text/plain')
                ->post($url.'?database='.$this->database.'&default_format=JSON');

            if (! $resp->successful()) {
                Log::error('ClickHouse Query Error: '.$resp->body());

                return ['error' => $resp->body(), 'status' => $resp->status()];
            }

            return $resp->json() ?? [];
        } catch (\Throwable $e) {
            Log::error('ClickHouse Exception: '.$e->getMessage());

            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Bulk Ingest BTRC IPDR Records via JSONEachRow
     */
    public function insertIpdrBatch(array $records): bool
    {
        if (empty($records)) {
            return true;
        }

        $lines = [];
        foreach ($records as $r) {
            $tenantId = isset($r['tenant_id']) ? (int) $r['tenant_id'] : 0;
            if ($tenantId <= 0) {
                throw new InvalidArgumentException('ClickHouse IPDR record requires a positive tenant_id.');
            }
            $lines[] = json_encode([
                'event_time' => $r['event_time'] ?? now()->format('Y-m-d H:i:s'),
                'username' => $r['username'],
                'tenant_id' => $tenantId,
                'framed_ip' => $r['framed_ip'],
                'nas_ip' => $r['nas_ip'] ?? '10.10.0.1',
                'public_nat_ip' => $r['public_nat_ip'] ?? $r['framed_ip'],
                'public_port_start' => (int) ($r['public_port_start'] ?? 1024),
                'public_port_end' => (int) ($r['public_port_end'] ?? 2047),
                'input_octets' => (int) ($r['input_octets'] ?? 0),
                'output_octets' => (int) ($r['output_octets'] ?? 0),
                'acct_session_id' => $r['acct_session_id'] ?? '',
                'calling_station_id' => $r['calling_station_id'] ?? '',
                'mac_address' => $r['mac_address'] ?? '',
                'event_type' => $r['event_type'] ?? 'INTERIM',
            ]);
        }

        $body = implode("\n", $lines);
        $url = $this->getBaseUrl().'/?database='.$this->database.'&query='.urlencode('INSERT INTO btrc_ipdr_records FORMAT JSONEachRow');

        try {
            $resp = Http::timeout(15)
                ->withBody($body, 'application/json')
                ->withHeaders([
                    'X-ClickHouse-User' => $this->user,
                    'X-ClickHouse-Key' => $this->password,
                ])
                ->post($url);

            return $resp->successful();
        } catch (\Throwable $e) {
            Log::error('ClickHouse IPDR Ingestion Failed: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Bulk Ingest High-Velocity FreeRADIUS radacct Telemetry into ClickHouse
     *
     * @param  array<int, array<string, mixed>>  $records
     */
    public function insertRadacctBatch(array $records): bool
    {
        if (empty($records)) {
            return true;
        }

        $lines = [];
        foreach ($records as $r) {
            $tenantId = isset($r['tenant_id']) ? (int) $r['tenant_id'] : 0;
            if ($tenantId <= 0) {
                throw new InvalidArgumentException('ClickHouse radacct record requires a positive tenant_id.');
            }
            $lines[] = json_encode([
                'radacctid' => (int) ($r['radacctid'] ?? rand(100000, 999999)),
                'acctsessionid' => (string) ($r['acctsessionid'] ?? $r['acct_session_id'] ?? ''),
                'acctuniqueid' => (string) ($r['acctuniqueid'] ?? md5(($r['acctsessionid'] ?? '').($r['username'] ?? ''))),
                'username' => (string) ($r['username'] ?? ''),
                'tenant_id' => $tenantId,
                'nasipaddress' => (string) ($r['nasipaddress'] ?? $r['nas_ip'] ?? '10.10.0.1'),
                'nasportid' => (string) ($r['nasportid'] ?? '0'),
                'acctstarttime' => (string) ($r['acctstarttime'] ?? now()->format('Y-m-d H:i:s')),
                'acctupdatetime' => (string) ($r['acctupdatetime'] ?? now()->format('Y-m-d H:i:s')),
                'acctstoptime' => isset($r['acctstoptime']) ? (string) $r['acctstoptime'] : null,
                'acctsessiontime' => (int) ($r['acctsessiontime'] ?? 0),
                'acctauthentic' => (string) ($r['acctauthentic'] ?? 'RADIUS'),
                'connectinfo_start' => (string) ($r['connectinfo_start'] ?? ''),
                'connectinfo_stop' => (string) ($r['connectinfo_stop'] ?? ''),
                'acctinputoctets' => (int) ($r['acctinputoctets'] ?? $r['input_octets'] ?? 0),
                'acctoutputoctets' => (int) ($r['acctoutputoctets'] ?? $r['output_octets'] ?? 0),
                'calledstationid' => (string) ($r['calledstationid'] ?? ''),
                'callingstationid' => (string) ($r['callingstationid'] ?? $r['calling_station_id'] ?? ''),
                'acctterminatecause' => (string) ($r['acctterminatecause'] ?? ''),
                'framedipaddress' => (string) ($r['framedipaddress'] ?? $r['framed_ip'] ?? '100.64.0.1'),
                'framedipv6prefix' => (string) ($r['framedipv6prefix'] ?? ''),
            ]);
        }

        $body = implode("\n", $lines);
        $url = $this->getBaseUrl().'/?database='.$this->database.'&query='.urlencode('INSERT INTO radacct_telemetry FORMAT JSONEachRow');

        try {
            $resp = Http::timeout(15)
                ->withBody($body, 'application/json')
                ->withHeaders([
                    'X-ClickHouse-User' => $this->user,
                    'X-ClickHouse-Key' => $this->password,
                ])
                ->post($url);

            return $resp->successful();
        } catch (\Throwable $e) {
            Log::error('ClickHouse radacct Ingestion Failed: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Sub-second forensic search for BTRC IPDR records
     */
    public function searchIpdr(
        ?string $ip = null,
        ?string $username = null,
        ?string $startTime = null,
        ?string $endTime = null,
        int $limit = 50
    ): array {
        $conditions = ['1=1'];
        $params = [];

        if ($ip) {
            $conditions[] = 'framed_ip = :ip';
            $params['ip'] = $ip;
        }

        if ($username) {
            $conditions[] = 'username = :username';
            $params['username'] = $username;
        }

        if ($startTime) {
            $conditions[] = 'event_time >= :start';
            $params['start'] = $startTime;
        }

        if ($endTime) {
            $conditions[] = 'event_time <= :end';
            $params['end'] = $endTime;
        }

        $sql = sprintf(
            'SELECT event_time, username, framed_ip, nas_ip, public_nat_ip, public_port_start, public_port_end, input_octets, output_octets, acct_session_id, calling_station_id '.
            'FROM btrc_ipdr_records WHERE %s ORDER BY event_time DESC LIMIT %d FORMAT JSON',
            implode(' AND ', $conditions),
            $limit
        );

        return $this->executeQuery($sql, $params);
    }
}
