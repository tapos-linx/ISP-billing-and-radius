<?php

declare(strict_types=1);

namespace App\Services\Network;

use App\Models\Nas;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Phase 3 Task 1: Strictly read-only MikroTik RouterOS import preview service.
 *
 * Fetches or parses PPPoE secrets (/ppp/secret), PPP profiles (/ppp/profile),
 * and IP pools (/ip/pool) into a normalized, tenant-scoped preview payload.
 *
 * Safety invariants:
 * - Only HTTP GET against READ_ONLY_PATHS is permitted.
 * - Never executes add/set/remove/disable/enable/script RouterOS commands.
 * - Never mutates FreeRADIUS tables, subscriber records, packages, IP pools, or NAS state.
 * - Never returns or logs plaintext PPPoE passwords or RouterOS API credentials.
 */
class MikrotikImportPreviewService
{
    public const READ_ONLY_PATHS = [
        '/ppp/secret',
        '/ppp/profile',
        '/ip/pool',
    ];

    /**
     * Forbidden path tokens representing mutating RouterOS commands.
     *
     * @var list<string>
     */
    private const FORBIDDEN_PATH_TOKENS = [
        'add',
        'set',
        'remove',
        'delete',
        'disable',
        'enable',
        'reset',
        'script',
        'export',
        'import',
        'reboot',
        'shutdown',
        'edit',
        'unset',
    ];

    /**
     * Build a normalized read-only import preview for a tenant-owned NAS router.
     *
     * @param  array<string, array<int, array<string, mixed>>>|null  $snapshot
     * @return array<string, mixed>
     */
    public function previewForNas(Nas $nas, ?array $snapshot = null): array
    {
        $sourceData = $this->fetchSourceData($nas, $snapshot);

        return $this->normalizeAndCheckConflicts(
            nas: $nas,
            source: $sourceData['source'],
            rawSecrets: $sourceData['pppoe_secrets'],
            rawProfiles: $sourceData['ppp_profiles'],
            rawPools: $sourceData['ip_pools'],
        );
    }

    /**
     * Load raw read-only source rows from snapshot, mock data, or allowlisted RouterOS REST GET endpoints.
     *
     * @param  array<string, array<int, array<string, mixed>>>|null  $snapshot
     * @return array{
     *   source: string,
     *   pppoe_secrets: array<int, array<string, mixed>>,
     *   ppp_profiles: array<int, array<string, mixed>>,
     *   ip_pools: array<int, array<string, mixed>>
     * }
     */
    public function fetchSourceData(Nas $nas, ?array $snapshot = null): array
    {
        $tenantId = (int) $nas->tenant_id;
        if ($tenantId <= 0) {
            throw new InvalidArgumentException("NAS {$nas->id} is missing a valid positive tenant_id.");
        }

        if ($snapshot !== null) {
            return [
                'source' => 'snapshot',
                'pppoe_secrets' => $this->extractRows($snapshot, 'pppoe_secrets', 'secrets'),
                'ppp_profiles' => $this->extractRows($snapshot, 'ppp_profiles', 'profiles'),
                'ip_pools' => $this->extractRows($snapshot, 'ip_pools', 'pools'),
            ];
        }

        if (config('mikrotik.mock', true)) {
            return [
                'source' => 'mock',
                'pppoe_secrets' => $this->mockPppoeSecrets(),
                'ppp_profiles' => $this->mockPppProfiles(),
                'ip_pools' => $this->mockIpPools(),
            ];
        }

        return [
            'source' => 'routeros_rest',
            'pppoe_secrets' => $this->fetchReadOnly($nas, '/ppp/secret'),
            'ppp_profiles' => $this->fetchReadOnly($nas, '/ppp/profile'),
            'ip_pools' => $this->fetchReadOnly($nas, '/ip/pool'),
        ];
    }

    /**
     * Enforce strict read-only RouterOS REST path allowlist.
     *
     * Throws InvalidArgumentException if the path is not explicitly allowlisted
     * or contains any mutating command token.
     */
    public function assertReadOnlyPath(string $path): void
    {
        $normalized = '/'.ltrim(trim($path), '/');
        $normalized = (string) preg_replace('#/+#', '/', $normalized);

        $lower = strtolower($normalized);
        foreach (self::FORBIDDEN_PATH_TOKENS as $token) {
            if (preg_match('#(?:^|/|-|\?)'.preg_quote($token, '#').'(?:$|/|-|\?)#', $lower) === 1) {
                throw new InvalidArgumentException("Forbidden mutating RouterOS path rejected: {$path}");
            }
        }

        if (! in_array($normalized, self::READ_ONLY_PATHS, true)) {
            throw new InvalidArgumentException("RouterOS path is not in the read-only allowlist: {$path}");
        }
    }

    /**
     * Issue a single read-only HTTP GET request to an allowlisted RouterOS REST endpoint.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function fetchReadOnly(Nas $nas, string $path): array
    {
        $this->assertReadOnlyPath($path);

        $host = (string) ($nas->api_host ?: $nas->nasname);
        $port = (int) ($nas->api_port ?: 8728);
        $username = (string) ($nas->api_username ?: 'admin');
        $useTls = (bool) ($nas->api_use_tls ?? true);
        $password = $this->resolveApiPassword($nas);

        $scheme = $useTls ? 'https' : 'http';
        $url = "{$scheme}://{$host}:{$port}/rest{$path}";

        $response = Http::withBasicAuth($username, $password)
            ->timeout(10)
            ->acceptJson()
            ->get($url);

        if (! $response->successful()) {
            Log::warning('MikroTik read-only preview request failed', [
                'tenant_id' => (int) $nas->tenant_id,
                'nas_id' => (int) $nas->id,
                'path' => $path,
                'status' => $response->status(),
            ]);

            throw new RuntimeException("RouterOS read-only preview failed for {$path}: HTTP {$response->status()}");
        }

        $decoded = $response->json();

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
    }

    /**
     * Decrypt the NAS API password strictly in memory for outbound basic auth.
     * Never return or log the output of this method.
     */
    private function resolveApiPassword(Nas $nas): string
    {
        if (! empty($nas->api_password_encrypted)) {
            try {
                return Crypt::decryptString((string) $nas->api_password_encrypted);
            } catch (Throwable) {
                return (string) $nas->api_password_encrypted;
            }
        }

        if (! empty($nas->secret)) {
            return (string) $nas->secret;
        }

        return '';
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawSecrets
     * @param  array<int, array<string, mixed>>  $rawProfiles
     * @param  array<int, array<string, mixed>>  $rawPools
     * @return array<string, mixed>
     */
    private function normalizeAndCheckConflicts(
        Nas $nas,
        string $source,
        array $rawSecrets,
        array $rawProfiles,
        array $rawPools,
    ): array {
        $tenantId = (int) $nas->tenant_id;

        PostgresTenantGuc::set($tenantId);

        $existingUsernames = $this->loadExistingUsernames($tenantId);
        $existingPackages = $this->loadExistingPackageNames($tenantId);
        $existingPools = $this->loadExistingPoolNames($tenantId);

        $validationWarnings = [];
        $conflicts = [];

        // 1. Normalize IP pools
        $pools = [];
        $seenPools = [];
        $poolNames = [];
        foreach ($rawPools as $idx => $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $ranges = trim((string) ($row['ranges'] ?? ''));
            $rowWarnings = [];
            $rowConflicts = [];

            if ($name === '') {
                $rowWarnings[] = 'missing_pool_name';
                $validationWarnings[] = ['entity' => 'ip_pool', 'index' => $idx, 'code' => 'missing_pool_name', 'message' => 'IP pool entry is missing a name.'];
            } else {
                $lowerName = strtolower($name);
                if (isset($seenPools[$lowerName])) {
                    $rowConflicts[] = 'duplicate_in_payload';
                    $conflicts[] = ['entity' => 'ip_pool', 'name' => $name, 'code' => 'duplicate_in_payload', 'message' => "Duplicate IP pool '{$name}' in RouterOS payload."];
                }
                $seenPools[$lowerName] = true;
                $poolNames[$lowerName] = true;

                if (isset($existingPools[$lowerName])) {
                    $rowConflicts[] = 'already_exists';
                    $conflicts[] = ['entity' => 'ip_pool', 'name' => $name, 'code' => 'already_exists', 'message' => "IP pool '{$name}' already exists for this tenant."];
                }
            }

            if ($ranges === '') {
                $rowWarnings[] = 'missing_pool_ranges';
                $validationWarnings[] = ['entity' => 'ip_pool', 'index' => $idx, 'name' => $name, 'code' => 'missing_pool_ranges', 'message' => "IP pool '{$name}' is missing address ranges."];
            }

            $pools[] = [
                'router_id' => $this->stringOrNull($row['.id'] ?? null),
                'name' => $name,
                'ranges' => $ranges,
                'next_pool' => $this->stringOrNull($row['next-pool'] ?? $row['next_pool'] ?? null),
                'comment' => $this->stringOrNull($row['comment'] ?? null),
                'warnings' => $rowWarnings,
                'conflicts' => $rowConflicts,
            ];
        }

        // 2. Normalize PPP profiles
        $profiles = [];
        $seenProfiles = [];
        $profileNames = [];
        foreach ($rawProfiles as $idx => $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $rateLimit = $this->stringOrNull($row['rate-limit'] ?? $row['rate_limit'] ?? null);
            $remoteAddress = $this->stringOrNull($row['remote-address'] ?? $row['remote_address'] ?? null);
            $rowWarnings = [];
            $rowConflicts = [];

            if ($name === '') {
                $rowWarnings[] = 'missing_profile_name';
                $validationWarnings[] = ['entity' => 'ppp_profile', 'index' => $idx, 'code' => 'missing_profile_name', 'message' => 'PPP profile entry is missing a name.'];
            } else {
                $lowerName = strtolower($name);
                if (isset($seenProfiles[$lowerName])) {
                    $rowConflicts[] = 'duplicate_in_payload';
                    $conflicts[] = ['entity' => 'ppp_profile', 'name' => $name, 'code' => 'duplicate_in_payload', 'message' => "Duplicate PPP profile '{$name}' in RouterOS payload."];
                }
                $seenProfiles[$lowerName] = true;
                $profileNames[$lowerName] = true;

                if (isset($existingPackages[$lowerName])) {
                    $rowConflicts[] = 'already_exists';
                    $conflicts[] = ['entity' => 'ppp_profile', 'name' => $name, 'code' => 'already_exists', 'message' => "Package matching PPP profile '{$name}' already exists for this tenant."];
                }
            }

            if ($rateLimit === null) {
                $rowWarnings[] = 'missing_rate_limit';
                $validationWarnings[] = ['entity' => 'ppp_profile', 'index' => $idx, 'name' => $name, 'code' => 'missing_rate_limit', 'message' => "PPP profile '{$name}' has no rate-limit defined."];
            }

            if ($remoteAddress !== null && filter_var($remoteAddress, FILTER_VALIDATE_IP) === false && ! isset($poolNames[strtolower($remoteAddress)])) {
                $rowWarnings[] = 'unknown_remote_pool';
                $validationWarnings[] = ['entity' => 'ppp_profile', 'index' => $idx, 'name' => $name, 'code' => 'unknown_remote_pool', 'message' => "PPP profile '{$name}' references remote pool '{$remoteAddress}' not found in snapshot."];
            }

            $profiles[] = [
                'router_id' => $this->stringOrNull($row['.id'] ?? null),
                'name' => $name,
                'rate_limit' => $rateLimit,
                'local_address' => $this->stringOrNull($row['local-address'] ?? $row['local_address'] ?? null),
                'remote_address' => $remoteAddress,
                'dns_server' => $this->stringOrNull($row['dns-server'] ?? $row['dns_server'] ?? null),
                'only_one' => $this->stringOrNull($row['only-one'] ?? $row['only_one'] ?? null),
                'comment' => $this->stringOrNull($row['comment'] ?? null),
                'warnings' => $rowWarnings,
                'conflicts' => $rowConflicts,
            ];
        }

        // 3. Normalize PPPoE secrets (STRICTLY MASKING PASSWORDS)
        $secrets = [];
        $seenUsernames = [];
        foreach ($rawSecrets as $idx => $row) {
            $username = trim((string) ($row['name'] ?? $row['username'] ?? ''));
            $service = strtolower(trim((string) ($row['service'] ?? 'any')));
            $profile = $this->stringOrNull($row['profile'] ?? null);
            $rawPassword = $row['password'] ?? null;
            $hasPassword = is_string($rawPassword) && $rawPassword !== '';
            $rowWarnings = [];
            $rowConflicts = [];

            if ($username === '') {
                $rowWarnings[] = 'missing_username';
                $validationWarnings[] = ['entity' => 'pppoe_secret', 'index' => $idx, 'code' => 'missing_username', 'message' => 'PPPoE secret entry is missing a username.'];
            } else {
                $lowerUsername = strtolower($username);
                if (isset($seenUsernames[$lowerUsername])) {
                    $rowConflicts[] = 'duplicate_in_payload';
                    $conflicts[] = ['entity' => 'pppoe_secret', 'username' => $username, 'code' => 'duplicate_in_payload', 'message' => "Duplicate PPPoE username '{$username}' in RouterOS payload."];
                }
                $seenUsernames[$lowerUsername] = true;

                if (isset($existingUsernames[$lowerUsername])) {
                    $rowConflicts[] = 'already_exists';
                    $conflicts[] = ['entity' => 'pppoe_secret', 'username' => $username, 'code' => 'already_exists', 'message' => "Subscriber '{$username}' already exists for this tenant."];
                }
            }

            if (! $hasPassword) {
                $rowWarnings[] = 'missing_password';
                $validationWarnings[] = ['entity' => 'pppoe_secret', 'index' => $idx, 'username' => $username, 'code' => 'missing_password', 'message' => "PPPoE secret '{$username}' has no password set."];
            }

            if ($profile === null) {
                $rowWarnings[] = 'missing_profile';
                $validationWarnings[] = ['entity' => 'pppoe_secret', 'index' => $idx, 'username' => $username, 'code' => 'missing_profile', 'message' => "PPPoE secret '{$username}' has no PPP profile assigned."];
            } elseif (! isset($profileNames[strtolower($profile)])) {
                $rowWarnings[] = 'unknown_profile';
                $validationWarnings[] = ['entity' => 'pppoe_secret', 'index' => $idx, 'username' => $username, 'code' => 'unknown_profile', 'message' => "PPPoE secret '{$username}' references profile '{$profile}' not found in snapshot."];
            }

            $secrets[] = [
                'router_id' => $this->stringOrNull($row['.id'] ?? null),
                'username' => $username,
                'service' => $service,
                'profile' => $profile,
                'local_address' => $this->stringOrNull($row['local-address'] ?? $row['local_address'] ?? null),
                'remote_address' => $this->stringOrNull($row['remote-address'] ?? $row['remote_address'] ?? null),
                'caller_id' => $this->stringOrNull($row['caller-id'] ?? $row['caller_id'] ?? null),
                'disabled' => $this->parseRouterBool($row['disabled'] ?? false),
                'comment' => $this->stringOrNull($row['comment'] ?? null),
                'password_present' => $hasPassword,
                'password_masked' => $hasPassword ? '********' : null,
                'warnings' => $rowWarnings,
                'conflicts' => $rowConflicts,
            ];
        }

        $payload = [
            'mode' => 'read_only_preview',
            'dry_run' => true,
            'writes_performed' => false,
            'tenant_id' => $tenantId,
            'nas_id' => (int) $nas->id,
            'nas_name' => (string) $nas->nasname,
            'source' => $source,
            'counts' => [
                'pppoe_secrets' => count($secrets),
                'ppp_profiles' => count($profiles),
                'ip_pools' => count($pools),
                'warnings' => count($validationWarnings),
                'conflicts' => count($conflicts),
            ],
            'pppoe_secrets' => $secrets,
            'ppp_profiles' => $profiles,
            'ip_pools' => $pools,
            'validation_warnings' => $validationWarnings,
            'conflicts' => $conflicts,
        ];

        // Structured audit log strictly excluding secrets and credentials.
        Log::info('MikroTik read-only import preview generated', [
            'tenant_id' => $tenantId,
            'nas_id' => (int) $nas->id,
            'source' => $source,
            'counts' => $payload['counts'],
        ]);

        return $payload;
    }

    /**
     * @return array<string, true>
     */
    private function loadExistingUsernames(int $tenantId): array
    {
        $rows = DB::table('subscribers')
            ->where('tenant_id', $tenantId)
            ->pluck('username');

        $map = [];
        foreach ($rows as $username) {
            $trimmed = strtolower(trim((string) $username));
            if ($trimmed !== '') {
                $map[$trimmed] = true;
            }
        }

        return $map;
    }

    /**
     * @return array<string, true>
     */
    private function loadExistingPackageNames(int $tenantId): array
    {
        $rows = DB::table('packages')
            ->where('tenant_id', $tenantId)
            ->pluck('name');

        $map = [];
        foreach ($rows as $name) {
            $trimmed = strtolower(trim((string) $name));
            if ($trimmed !== '') {
                $map[$trimmed] = true;
            }
        }

        return $map;
    }

    /**
     * @return array<string, true>
     */
    private function loadExistingPoolNames(int $tenantId): array
    {
        $rows = DB::table('ip_pools')
            ->where('tenant_id', $tenantId)
            ->pluck('pool_name');

        $map = [];
        foreach ($rows as $name) {
            $trimmed = strtolower(trim((string) $name));
            if ($trimmed !== '') {
                $map[$trimmed] = true;
            }
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<int, array<string, mixed>>
     */
    private function extractRows(array $snapshot, string $primaryKey, string $aliasKey): array
    {
        $rows = $snapshot[$primaryKey] ?? $snapshot[$aliasKey] ?? [];
        if (! is_array($rows)) {
            return [];
        }

        return array_values(array_filter($rows, 'is_array'));
    }

    private function stringOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function parseRouterBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['true', 'yes', '1'], true);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function mockPppoeSecrets(): array
    {
        return [
            [
                '.id' => '*1A',
                'name' => 'demo_pppoe_01',
                'password' => 'mock-secret-never-exposed-1',
                'service' => 'pppoe',
                'profile' => '20M-Home',
                'remote-address' => '100.64.10.2',
                'caller-id' => '00:1A:2B:3C:4D:01',
                'disabled' => 'false',
                'comment' => 'Demo subscriber 1',
            ],
            [
                '.id' => '*1B',
                'name' => 'demo_pppoe_02',
                'password' => 'mock-secret-never-exposed-2',
                'service' => 'pppoe',
                'profile' => '50M-Pro',
                'remote-address' => '',
                'caller-id' => '00:1A:2B:3C:4D:02',
                'disabled' => 'false',
                'comment' => 'Demo subscriber 2',
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function mockPppProfiles(): array
    {
        return [
            [
                '.id' => '*P1',
                'name' => '20M-Home',
                'rate-limit' => '20M/20M',
                'local-address' => '100.64.10.1',
                'remote-address' => 'pppoe_pool_main',
                'dns-server' => '1.1.1.1,8.8.8.8',
                'only-one' => 'yes',
            ],
            [
                '.id' => '*P2',
                'name' => '50M-Pro',
                'rate-limit' => '50M/50M',
                'local-address' => '100.64.10.1',
                'remote-address' => 'pppoe_pool_main',
                'dns-server' => '1.1.1.1,8.8.8.8',
                'only-one' => 'yes',
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function mockIpPools(): array
    {
        return [
            [
                '.id' => '*IP1',
                'name' => 'pppoe_pool_main',
                'ranges' => '100.64.10.2-100.64.10.254',
                'next-pool' => null,
                'comment' => 'Primary CGNAT PPPoE pool',
            ],
        ];
    }
}
