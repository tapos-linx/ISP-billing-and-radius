<?php

declare(strict_types=1);

namespace App\Services\Network;

use App\Models\Nas;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Phase 3 Task 2: Strictly read-only dry-run diff report comparing imported
 * MikroTik RouterOS PPPoE users against tenant-scoped FreeRADIUS radcheck/radreply rows.
 *
 * Safety invariants:
 * - Zero DB mutations: never inserts, updates, or deletes radcheck, radreply, radusergroup, or subscribers.
 * - Strict tenant isolation: enforces PostgresTenantGuc::set($tenantId) and explicit tenant_id filtering.
 * - Zero plaintext secret leakage: compares passwords strictly in memory and outputs redacted equality flags only.
 * - Deterministic buckets: to_create, to_update, unchanged, orphaned_in_radius.
 */
class MikrotikRadiusDiffService
{
    public function __construct(
        private readonly MikrotikImportPreviewService $previewService,
    ) {}

    /**
     * Build a tenant-scoped dry-run diff report for a NAS router.
     *
     * @param  array<string, array<int, array<string, mixed>>>|null  $snapshot
     * @return array<string, mixed>
     */
    public function diffForNas(Nas $nas, ?array $snapshot = null): array
    {
        $tenantId = (int) $nas->tenant_id;
        if ($tenantId <= 0) {
            throw new InvalidArgumentException("NAS {$nas->id} is missing a valid positive tenant_id.");
        }

        $sourceData = $this->previewService->fetchSourceData($nas, $snapshot);

        return $this->computeDiff(
            nas: $nas,
            tenantId: $tenantId,
            source: $sourceData['source'],
            rawSecrets: $sourceData['pppoe_secrets'],
            rawProfiles: $sourceData['ppp_profiles'],
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawSecrets
     * @param  array<int, array<string, mixed>>  $rawProfiles
     * @return array<string, mixed>
     */
    private function computeDiff(
        Nas $nas,
        int $tenantId,
        string $source,
        array $rawSecrets,
        array $rawProfiles,
    ): array {
        PostgresTenantGuc::set($tenantId);

        $profilesByName = $this->indexProfiles($rawProfiles);
        $mikrotikUsers = $this->indexMikrotikUsers($rawSecrets, $profilesByName);

        $radcheckByUser = $this->loadTenantRadcheck($tenantId);
        $radreplyByUser = $this->loadTenantRadreply($tenantId);

        $radiusUsernames = array_unique(array_merge(array_keys($radcheckByUser), array_keys($radreplyByUser)));
        sort($radiusUsernames);

        // Only query radusergroup (reference table without tenant_id) for usernames
        // already verified as belonging to this tenant's radcheck/radreply.
        $tenantRadiusUsernames = [];
        foreach ($radiusUsernames as $lowerUser) {
            foreach (($radcheckByUser[$lowerUser] ?? []) as $row) {
                $tenantRadiusUsernames[$row['username']] = true;
            }
            foreach (($radreplyByUser[$lowerUser] ?? []) as $row) {
                $tenantRadiusUsernames[$row['username']] = true;
            }
        }
        $radusergroupByUser = $this->loadScopedRadusergroup(array_keys($tenantRadiusUsernames));

        $toCreate = [];
        $toUpdate = [];
        $unchanged = [];
        $orphanedInRadius = [];

        $mikrotikKeys = array_keys($mikrotikUsers);
        sort($mikrotikKeys);

        foreach ($mikrotikKeys as $lowerUser) {
            $mt = $mikrotikUsers[$lowerUser];
            $checkRows = $radcheckByUser[$lowerUser] ?? [];
            $replyRows = $radreplyByUser[$lowerUser] ?? [];
            $groupRows = $radusergroupByUser[$lowerUser] ?? [];

            $inRadius = ($checkRows !== [] || $replyRows !== []);

            if (! $inRadius) {
                $toCreate[] = [
                    'username' => $mt['username'],
                    'service' => $mt['service'],
                    'profile' => $mt['profile'],
                    'disabled' => $mt['disabled'],
                    'password_present' => $mt['password_present'],
                    'password_status' => $mt['password_present'] ? 'missing_in_radius' : 'missing_in_both',
                    'desired' => $this->buildDesiredSummary($mt),
                    'changes' => [],
                    'duplicate_in_mikrotik' => $mt['duplicate'],
                ];

                continue;
            }

            $comparison = $this->compareUser($mt, $checkRows, $replyRows, $groupRows);

            if ($comparison['changes'] !== []) {
                $toUpdate[] = [
                    'username' => $mt['username'],
                    'service' => $mt['service'],
                    'profile' => $mt['profile'],
                    'disabled' => $mt['disabled'],
                    'password_present' => $mt['password_present'],
                    'password_status' => $comparison['password_status'],
                    'changes' => $comparison['changes'],
                    'duplicate_in_mikrotik' => $mt['duplicate'],
                ];
            } else {
                $unchanged[] = [
                    'username' => $mt['username'],
                    'service' => $mt['service'],
                    'profile' => $mt['profile'],
                    'disabled' => $mt['disabled'],
                    'password_present' => $mt['password_present'],
                    'password_status' => $comparison['password_status'],
                    'duplicate_in_mikrotik' => $mt['duplicate'],
                ];
            }
        }

        foreach ($radiusUsernames as $lowerUser) {
            if (isset($mikrotikUsers[$lowerUser])) {
                continue;
            }

            $checkRows = $radcheckByUser[$lowerUser] ?? [];
            $replyRows = $radreplyByUser[$lowerUser] ?? [];
            $groupRows = $radusergroupByUser[$lowerUser] ?? [];

            $displayUsername = $checkRows[0]['username'] ?? $replyRows[0]['username'] ?? $lowerUser;
            $subscriberId = $checkRows[0]['subscriber_id'] ?? $replyRows[0]['subscriber_id'] ?? null;

            $checkAttrs = [];
            foreach ($checkRows as $row) {
                $attr = $row['attribute'];
                if ($this->isSensitiveAttribute($attr)) {
                    $checkAttrs[] = $attr.' (redacted)';
                } else {
                    $checkAttrs[] = $attr;
                }
            }

            $replyMap = $this->indexAttributes($replyRows);

            $orphanedInRadius[] = [
                'username' => $displayUsername,
                'subscriber_id' => $subscriberId,
                'radcheck_attributes' => array_values(array_unique($checkAttrs)),
                'radreply_summary' => [
                    'rate_limit' => $replyMap['Mikrotik-Rate-Limit']['value'] ?? null,
                    'framed_pool' => $replyMap['Framed-Pool']['value'] ?? null,
                    'framed_ip_address' => $replyMap['Framed-IP-Address']['value'] ?? null,
                ],
                'groups' => array_values(array_unique(array_column($groupRows, 'groupname'))),
            ];
        }

        $summary = [
            'mikrotik_users' => count($mikrotikUsers),
            'radius_users' => count($radiusUsernames),
            'to_create' => count($toCreate),
            'to_update' => count($toUpdate),
            'unchanged' => count($unchanged),
            'orphaned_in_radius' => count($orphanedInRadius),
        ];

        $report = [
            'mode' => 'dry_run_diff',
            'dry_run' => true,
            'writes_performed' => false,
            'tenant_id' => $tenantId,
            'nas_id' => (int) $nas->id,
            'nas_name' => (string) $nas->nasname,
            'source' => $source,
            'summary' => $summary,
            'to_create' => $toCreate,
            'to_update' => $toUpdate,
            'unchanged' => $unchanged,
            'orphaned_in_radius' => $orphanedInRadius,
        ];

        // Structured audit log strictly excluding secrets and passwords.
        Log::info('MikroTik FreeRADIUS dry-run diff generated', [
            'tenant_id' => $tenantId,
            'nas_id' => (int) $nas->id,
            'source' => $source,
            'summary' => $summary,
        ]);

        return $report;
    }

    /**
     * @param  array<string, mixed>  $mt
     * @param  array<int, array{subscriber_id: string|null, username: string, attribute: string, op: string, value: string}>  $checkRows
     * @param  array<int, array{subscriber_id: string|null, username: string, attribute: string, op: string, value: string}>  $replyRows
     * @param  array<int, array{username: string, groupname: string, priority: int}>  $groupRows
     * @return array{password_status: string, changes: list<array<string, mixed>>}
     */
    private function compareUser(array $mt, array $checkRows, array $replyRows, array $groupRows): array
    {
        $checkMap = $this->indexAttributes($checkRows);
        $replyMap = $this->indexAttributes($replyRows);
        $changes = [];

        // 1. Password comparison strictly in memory (NEVER emit plaintext or hash).
        $passwordStatus = $this->comparePassword($mt['password_raw'], $checkMap);
        if (in_array($passwordStatus, ['mismatch', 'missing_in_radius', 'legacy_cleartext_match', 'legacy_cleartext_mismatch'], true)) {
            $changes[] = [
                'field' => 'password',
                'table' => 'radcheck',
                'status' => $passwordStatus,
                'from' => $this->passwordFromLabel($checkMap),
                'to' => $mt['password_present'] ? 'SSHA-Password (redacted)' : null,
            ];
        }

        // 2. Disabled / Auth-Type := Reject drift.
        $currentAuthType = $checkMap['Auth-Type']['value'] ?? null;
        $isRejectedInRadius = $currentAuthType !== null && strcasecmp($currentAuthType, 'Reject') === 0;
        if ($mt['disabled'] && ! $isRejectedInRadius) {
            $changes[] = [
                'field' => 'auth_type',
                'table' => 'radcheck',
                'attribute' => 'Auth-Type',
                'from' => $currentAuthType,
                'to' => 'Reject',
            ];
        } elseif (! $mt['disabled'] && $isRejectedInRadius) {
            $changes[] = [
                'field' => 'auth_type',
                'table' => 'radcheck',
                'attribute' => 'Auth-Type',
                'from' => $currentAuthType,
                'to' => null,
            ];
        }

        // 3. Calling-Station-Id (caller-id) drift when specified on either side.
        $desiredCallerId = $mt['caller_id'];
        $currentCallerId = $checkMap['Calling-Station-Id']['value'] ?? null;
        if (($desiredCallerId !== null || $currentCallerId !== null) && ! $this->sameTrimmedString($desiredCallerId, $currentCallerId, true)) {
            $changes[] = [
                'field' => 'calling_station_id',
                'table' => 'radcheck',
                'attribute' => 'Calling-Station-Id',
                'from' => $currentCallerId,
                'to' => $desiredCallerId,
            ];
        }

        // 4. Mikrotik-Rate-Limit drift.
        $desiredRateLimit = $mt['rate_limit'];
        $currentRateLimit = $replyMap['Mikrotik-Rate-Limit']['value'] ?? null;
        if ($desiredRateLimit !== null && ! $this->sameTrimmedString($desiredRateLimit, $currentRateLimit, true)) {
            $changes[] = [
                'field' => 'rate_limit',
                'table' => 'radreply',
                'attribute' => 'Mikrotik-Rate-Limit',
                'from' => $currentRateLimit,
                'to' => $desiredRateLimit,
            ];
        }

        // 5. Framed-Pool drift.
        $desiredPool = $mt['pool'];
        $currentPool = $replyMap['Framed-Pool']['value'] ?? null;
        if ($desiredPool !== null && ! $this->sameTrimmedString($desiredPool, $currentPool, false)) {
            $changes[] = [
                'field' => 'framed_pool',
                'table' => 'radreply',
                'attribute' => 'Framed-Pool',
                'from' => $currentPool,
                'to' => $desiredPool,
            ];
        }

        // 6. Framed-IP-Address drift (static remote IP).
        $desiredIp = $mt['remote_ip'];
        $currentIp = $replyMap['Framed-IP-Address']['value'] ?? null;
        if (($desiredIp !== null || $currentIp !== null) && ! $this->sameTrimmedString($desiredIp, $currentIp, false)) {
            $changes[] = [
                'field' => 'framed_ip_address',
                'table' => 'radreply',
                'attribute' => 'Framed-IP-Address',
                'from' => $currentIp,
                'to' => $desiredIp,
            ];
        }

        // 7. Profile / radusergroup drift (only when tenant-scoped group rows exist).
        if ($groupRows !== [] && $mt['profile'] !== null) {
            $currentGroups = array_values(array_unique(array_column($groupRows, 'groupname')));
            $matchesProfile = false;
            foreach ($currentGroups as $groupname) {
                if (strcasecmp($groupname, $mt['profile']) === 0) {
                    $matchesProfile = true;
                    break;
                }
            }
            if (! $matchesProfile) {
                $changes[] = [
                    'field' => 'profile_group',
                    'table' => 'radusergroup',
                    'attribute' => 'groupname',
                    'from' => $currentGroups,
                    'to' => $mt['profile'],
                ];
            }
        }

        return [
            'password_status' => $passwordStatus,
            'changes' => $changes,
        ];
    }

    /**
     * Compare a MikroTik PPPoE password against FreeRADIUS radcheck password entries
     * strictly in memory. Returns only a redacted status token.
     *
     * @param  array<string, array{subscriber_id: string|null, username: string, attribute: string, op: string, value: string}>  $checkMap
     */
    private function comparePassword(string $mikrotikPassword, array $checkMap): string
    {
        $hasMikrotikPassword = $mikrotikPassword !== '';

        $sshaRow = $checkMap['SSHA-Password'] ?? null;
        $cleartextRow = $checkMap['Cleartext-Password'] ?? null;

        if ($sshaRow === null && $cleartextRow === null) {
            foreach ($checkMap as $attr => $row) {
                if ($this->isSensitiveAttribute($attr)) {
                    return $hasMikrotikPassword ? 'unverifiable_scheme' : 'missing_in_mikrotik';
                }
            }

            return $hasMikrotikPassword ? 'missing_in_radius' : 'missing_in_both';
        }

        if (! $hasMikrotikPassword) {
            return 'missing_in_mikrotik';
        }

        if ($sshaRow !== null) {
            $verified = $this->verifySsha($mikrotikPassword, $sshaRow['value']);
            if ($verified === null) {
                return 'unverifiable_scheme';
            }

            return $verified ? 'matches' : 'mismatch';
        }

        // Legacy Cleartext-Password present — flag drift even if equal so it can be migrated to SSHA-Password.
        $equal = hash_equals($cleartextRow['value'], $mikrotikPassword);

        return $equal ? 'legacy_cleartext_match' : 'legacy_cleartext_mismatch';
    }

    /**
     * Verify a plaintext password against a FreeRADIUS {SSHA} hash in constant time.
     * Returns null when the stored value is not a valid {SSHA} digest.
     */
    private function verifySsha(string $plain, string $stored): ?bool
    {
        if (! str_starts_with($stored, '{SSHA}')) {
            return null;
        }

        $decoded = base64_decode(substr($stored, 6), true);
        if ($decoded === false || strlen($decoded) <= 20) {
            return null;
        }

        $expectedDigest = substr($decoded, 0, 20);
        $salt = substr($decoded, 20);
        $computedDigest = sha1($plain.$salt, true);

        return hash_equals($expectedDigest, $computedDigest);
    }

    /**
     * @param  array<string, array{subscriber_id: string|null, username: string, attribute: string, op: string, value: string}>  $checkMap
     */
    private function passwordFromLabel(array $checkMap): ?string
    {
        if (isset($checkMap['SSHA-Password'])) {
            return 'SSHA-Password (redacted)';
        }
        if (isset($checkMap['Cleartext-Password'])) {
            return 'Cleartext-Password (redacted)';
        }

        foreach (array_keys($checkMap) as $attr) {
            if ($this->isSensitiveAttribute($attr)) {
                return $attr.' (redacted)';
            }
        }

        return null;
    }

    private function isSensitiveAttribute(string $attribute): bool
    {
        $lower = strtolower($attribute);

        return str_contains($lower, 'password') || str_contains($lower, 'secret') || $lower === 'user-password';
    }

    /**
     * @param  array<string, mixed>  $mt
     * @return array<string, mixed>
     */
    private function buildDesiredSummary(array $mt): array
    {
        return [
            'rate_limit' => $mt['rate_limit'],
            'framed_pool' => $mt['pool'],
            'framed_ip_address' => $mt['remote_ip'],
            'calling_station_id' => $mt['caller_id'],
            'auth_type' => $mt['disabled'] ? 'Reject' : null,
            'password_attribute' => $mt['password_present'] ? 'SSHA-Password (redacted)' : null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawProfiles
     * @return array<string, array{name: string, rate_limit: string|null, remote_address: string|null}>
     */
    private function indexProfiles(array $rawProfiles): array
    {
        $indexed = [];
        foreach ($rawProfiles as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $indexed[strtolower($name)] = [
                'name' => $name,
                'rate_limit' => $this->stringOrNull($row['rate-limit'] ?? $row['rate_limit'] ?? null),
                'remote_address' => $this->stringOrNull($row['remote-address'] ?? $row['remote_address'] ?? null),
            ];
        }

        return $indexed;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawSecrets
     * @param  array<string, array{name: string, rate_limit: string|null, remote_address: string|null}>  $profilesByName
     * @return array<string, array{
     *   username: string,
     *   service: string,
     *   profile: string|null,
     *   rate_limit: string|null,
     *   pool: string|null,
     *   remote_ip: string|null,
     *   caller_id: string|null,
     *   disabled: bool,
     *   password_present: bool,
     *   password_raw: string,
     *   duplicate: bool
     * }>
     */
    private function indexMikrotikUsers(array $rawSecrets, array $profilesByName): array
    {
        $users = [];

        foreach ($rawSecrets as $row) {
            $username = trim((string) ($row['name'] ?? $row['username'] ?? ''));
            if ($username === '') {
                continue;
            }

            $lowerUser = strtolower($username);
            if (isset($users[$lowerUser])) {
                $users[$lowerUser]['duplicate'] = true;

                continue;
            }

            $profileName = $this->stringOrNull($row['profile'] ?? null);
            $profile = $profileName !== null ? ($profilesByName[strtolower($profileName)] ?? null) : null;

            $remoteAddress = $this->stringOrNull($row['remote-address'] ?? $row['remote_address'] ?? null);
            $remoteIp = null;
            $pool = null;

            if ($remoteAddress !== null) {
                if (filter_var($remoteAddress, FILTER_VALIDATE_IP) !== false) {
                    $remoteIp = $remoteAddress;
                } else {
                    $pool = $remoteAddress;
                }
            }

            if ($pool === null && $profile !== null && $profile['remote_address'] !== null) {
                if (filter_var($profile['remote_address'], FILTER_VALIDATE_IP) === false) {
                    $pool = $profile['remote_address'];
                }
            }

            $rawPassword = $row['password'] ?? '';
            $passwordRaw = is_string($rawPassword) ? $rawPassword : '';

            $users[$lowerUser] = [
                'username' => $username,
                'service' => strtolower(trim((string) ($row['service'] ?? 'any'))),
                'profile' => $profileName,
                'rate_limit' => $profile['rate_limit'] ?? null,
                'pool' => $pool,
                'remote_ip' => $remoteIp,
                'caller_id' => $this->stringOrNull($row['caller-id'] ?? $row['caller_id'] ?? null),
                'disabled' => $this->parseRouterBool($row['disabled'] ?? false),
                'password_present' => $passwordRaw !== '',
                'password_raw' => $passwordRaw,
                'duplicate' => false,
            ];
        }

        return $users;
    }

    /**
     * @return array<string, array<int, array{subscriber_id: string|null, username: string, attribute: string, op: string, value: string}>>
     */
    private function loadTenantRadcheck(int $tenantId): array
    {
        $rows = DB::table('radcheck')
            ->select(['subscriber_id', 'username', 'attribute', 'op', 'value'])
            ->where('tenant_id', $tenantId)
            ->orderBy('id')
            ->get();

        return $this->groupRadiusRows($rows);
    }

    /**
     * @return array<string, array<int, array{subscriber_id: string|null, username: string, attribute: string, op: string, value: string}>>
     */
    private function loadTenantRadreply(int $tenantId): array
    {
        $rows = DB::table('radreply')
            ->select(['subscriber_id', 'username', 'attribute', 'op', 'value'])
            ->where('tenant_id', $tenantId)
            ->orderBy('id')
            ->get();

        return $this->groupRadiusRows($rows);
    }

    /**
     * @param  iterable<int, object>  $rows
     * @return array<string, array<int, array{subscriber_id: string|null, username: string, attribute: string, op: string, value: string}>>
     */
    private function groupRadiusRows(iterable $rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $username = trim((string) ($row->username ?? ''));
            if ($username === '') {
                continue;
            }
            $grouped[strtolower($username)][] = [
                'subscriber_id' => isset($row->subscriber_id) ? (string) $row->subscriber_id : null,
                'username' => $username,
                'attribute' => (string) ($row->attribute ?? ''),
                'op' => (string) ($row->op ?? ':='),
                'value' => (string) ($row->value ?? ''),
            ];
        }

        return $grouped;
    }

    /**
     * @param  list<string>  $usernames
     * @return array<string, array<int, array{username: string, groupname: string, priority: int}>>
     */
    private function loadScopedRadusergroup(array $usernames): array
    {
        if ($usernames === []) {
            return [];
        }

        $rows = DB::table('radusergroup')
            ->select(['username', 'groupname', 'priority'])
            ->whereIn('username', $usernames)
            ->orderBy('priority')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $username = trim((string) ($row->username ?? ''));
            if ($username === '') {
                continue;
            }
            $grouped[strtolower($username)][] = [
                'username' => $username,
                'groupname' => (string) ($row->groupname ?? ''),
                'priority' => (int) ($row->priority ?? 1),
            ];
        }

        return $grouped;
    }

    /**
     * @param  array<int, array{subscriber_id: string|null, username: string, attribute: string, op: string, value: string}>  $rows
     * @return array<string, array{subscriber_id: string|null, username: string, attribute: string, op: string, value: string}>
     */
    private function indexAttributes(array $rows): array
    {
        $map = [];
        foreach ($rows as $row) {
            $map[$row['attribute']] = $row;
        }

        return $map;
    }

    private function sameTrimmedString(?string $a, ?string $b, bool $caseInsensitive): bool
    {
        $left = trim((string) ($a ?? ''));
        $right = trim((string) ($b ?? ''));

        return $caseInsensitive ? strcasecmp($left, $right) === 0 : $left === $right;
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
}
