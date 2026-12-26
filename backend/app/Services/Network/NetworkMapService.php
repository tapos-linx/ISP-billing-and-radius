<?php

declare(strict_types=1);

namespace App\Services\Network;

use App\Models\FiberPath;
use App\Models\Olt;
use App\Models\Pop;
use App\Models\Splitter;
use App\Models\Subscriber;
use Illuminate\Support\Facades\DB;

/**
 * Phase 5 Task 2: Strictly read-only network topology map and outage-impact service.
 *
 * All queries are explicitly scoped by tenant_id, avoid N+1 lookups, keep
 * geo-coordinates as exact decimal strings (no float drift), and never expose
 * secrets (snmp_community, auth_secret, passwords, PPPoE secrets, or payment creds).
 */
final class NetworkMapService
{
    public const DEFAULT_PER_PAGE = 100;

    public const MAX_PER_PAGE = 500;

    /**
     * Build a tenant-scoped read-only network topology map payload.
     *
     * @param  array{
     *     pop_id?: int|null,
     *     status?: string|null,
     *     per_page?: int|null,
     *     page?: int|null,
     *     include_subscribers?: bool|null,
     * }  $filters
     * @return array<string, mixed>
     */
    public function buildMap(int $tenantId, array $filters = []): array
    {
        $popIdFilter = isset($filters['pop_id']) ? (int) $filters['pop_id'] : null;
        $statusFilter = isset($filters['status']) && $filters['status'] !== '' ? (string) $filters['status'] : null;
        $perPage = min(max((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), 1), self::MAX_PER_PAGE);
        $page = max((int) ($filters['page'] ?? 1), 1);
        $includeSubscribers = (bool) ($filters['include_subscribers'] ?? true);

        $popsQuery = Pop::withoutGlobalScopes()
            ->select([
                'id',
                'pop_id',
                'tenant_id',
                'code',
                'name',
                'zone_id',
                'address',
                'latitude',
                'longitude',
                'status',
            ])
            ->where('tenant_id', $tenantId)
            ->orderBy('id');

        if ($popIdFilter !== null) {
            $popsQuery->where('id', $popIdFilter);
        }
        if ($statusFilter !== null) {
            $popsQuery->where('status', $statusFilter);
        }

        $pops = $popsQuery->get();
        $popIds = $pops->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $oltsQuery = Olt::withoutGlobalScopes()
            ->select([
                'id',
                'olt_id',
                'tenant_id',
                'pop_id',
                'name',
                'vendor',
                'ip_address',
                'latitude',
                'longitude',
                'total_pon_ports',
                'status',
            ])
            ->where('tenant_id', $tenantId)
            ->orderBy('id');

        if ($popIdFilter !== null) {
            $oltsQuery->where('pop_id', $popIdFilter);
        }
        if ($statusFilter !== null) {
            $oltsQuery->where('status', $statusFilter);
        }

        $olts = $oltsQuery->get();
        $oltIds = $olts->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $splittersQuery = Splitter::withoutGlobalScopes()
            ->select([
                'id',
                'splitter_id',
                'tenant_id',
                'olt_record_id',
                'pon_port',
                'distribution_box_id',
                'code',
                'name',
                'split_ratio',
                'total_ports',
                'used_ports',
                'latitude',
                'longitude',
                'status',
            ])
            ->where('tenant_id', $tenantId)
            ->orderBy('id');

        if ($popIdFilter !== null) {
            if ($oltIds === []) {
                $splitters = collect();
            } else {
                $splitters = $splittersQuery->whereIn('olt_record_id', $oltIds)->get();
            }
        } else {
            if ($statusFilter !== null) {
                $splittersQuery->where('status', $statusFilter);
            }
            $splitters = $splittersQuery->get();
        }

        $splitterIds = $splitters->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $fiberPathsQuery = FiberPath::withoutGlobalScopes()
            ->select([
                'id',
                'fiber_path_id',
                'tenant_id',
                'code',
                'name',
                'path_type',
                'source_type',
                'source_id',
                'target_type',
                'target_id',
                'geometry',
                'length_meters',
                'fiber_cores',
                'status',
            ])
            ->where('tenant_id', $tenantId)
            ->orderBy('id');

        if ($statusFilter !== null && in_array($statusFilter, ['active', 'degraded', 'cut', 'maintenance', 'inactive'], true)) {
            $fiberPathsQuery->where('status', $statusFilter);
        }

        if ($popIdFilter !== null) {
            $fiberPathsQuery->where(function ($q) use ($popIds, $oltIds, $splitterIds): void {
                $q->where(function ($sub) use ($popIds): void {
                    $sub->where('source_type', 'pop')->whereIn('source_id', $popIds ?: [-1]);
                })->orWhere(function ($sub) use ($popIds): void {
                    $sub->where('target_type', 'pop')->whereIn('target_id', $popIds ?: [-1]);
                })->orWhere(function ($sub) use ($oltIds): void {
                    $sub->where('source_type', 'olt')->whereIn('source_id', $oltIds ?: [-1]);
                })->orWhere(function ($sub) use ($oltIds): void {
                    $sub->where('target_type', 'olt')->whereIn('target_id', $oltIds ?: [-1]);
                })->orWhere(function ($sub) use ($splitterIds): void {
                    $sub->where('source_type', 'splitter')->whereIn('source_id', $splitterIds ?: [-1]);
                })->orWhere(function ($sub) use ($splitterIds): void {
                    $sub->where('target_type', 'splitter')->whereIn('target_id', $splitterIds ?: [-1]);
                });
            });
        }

        $fiberPaths = $fiberPathsQuery->get();

        $subscribersPayload = [
            'data' => [],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => 0,
                'last_page' => 1,
            ],
        ];

        if ($includeSubscribers) {
            $subQuery = Subscriber::withoutGlobalScopes()
                ->select([
                    'subscriber_id',
                    'tenant_id',
                    'username',
                    'phone_number',
                    'status',
                    'olt_record_id',
                    'splitter_id',
                    'latitude',
                    'longitude',
                ])
                ->where('tenant_id', $tenantId)
                ->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->orderBy('subscriber_id');

            if ($popIdFilter !== null) {
                if ($oltIds === [] && $splitterIds === []) {
                    $subQuery->whereRaw('1 = 0');
                } else {
                    $subQuery->where(function ($q) use ($oltIds, $splitterIds): void {
                        if ($oltIds !== []) {
                            $q->whereIn('olt_record_id', $oltIds);
                        }
                        if ($splitterIds !== []) {
                            $q->orWhereIn('splitter_id', $splitterIds);
                        }
                    });
                }
            }

            $totalSubscribers = (clone $subQuery)->count();
            $lastPage = max((int) ceil($totalSubscribers / $perPage), 1);
            $subscriberRows = $subQuery
                ->forPage($page, $perPage)
                ->get();

            $subscribersPayload = [
                'data' => $subscriberRows->map(fn (Subscriber $s): array => $this->formatSubscriber($s))->values()->all(),
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $totalSubscribers,
                    'last_page' => $lastPage,
                ],
            ];
        }

        return [
            'mode' => 'read_only',
            'tenant_id' => $tenantId,
            'counts' => [
                'pops' => $pops->count(),
                'olts' => $olts->count(),
                'splitters' => $splitters->count(),
                'fiber_paths' => $fiberPaths->count(),
                'subscribers_geo' => $subscribersPayload['pagination']['total'],
            ],
            'pops' => $pops->map(fn (Pop $p): array => $this->formatPop($p))->values()->all(),
            'olts' => $olts->map(fn (Olt $o): array => $this->formatOlt($o))->values()->all(),
            'splitters' => $splitters->map(fn (Splitter $s): array => $this->formatSplitter($s))->values()->all(),
            'fiber_paths' => $fiberPaths->map(fn (FiberPath $fp): array => $this->formatFiberPath($fp))->values()->all(),
            'subscribers' => $subscribersPayload,
        ];
    }

    /**
     * Traverse POP -> OLTs -> Splitters -> Subscribers (or OLT -> Splitters -> Subscribers)
     * strictly scoped to tenant_id. Returns null if the target POP/OLT does not exist in tenant.
     *
     * @return array<string, mixed>|null
     */
    public function lookupOutageImpact(
        int $tenantId,
        ?int $popId = null,
        ?int $oltId = null,
        int $perPage = self::DEFAULT_PER_PAGE,
        int $page = 1,
    ): ?array {
        $perPage = min(max($perPage, 1), self::MAX_PER_PAGE);
        $page = max($page, 1);

        $targetType = null;
        $target = null;

        if ($popId !== null) {
            /** @var Pop|null $pop */
            $pop = Pop::withoutGlobalScopes()
                ->select([
                    'id',
                    'pop_id',
                    'tenant_id',
                    'code',
                    'name',
                    'zone_id',
                    'address',
                    'latitude',
                    'longitude',
                    'status',
                ])
                ->where('tenant_id', $tenantId)
                ->where('id', $popId)
                ->first();

            if ($pop === null) {
                return null;
            }

            $targetType = 'pop';
            $target = $this->formatPop($pop);

            $olts = Olt::withoutGlobalScopes()
                ->select([
                    'id',
                    'olt_id',
                    'tenant_id',
                    'pop_id',
                    'name',
                    'vendor',
                    'ip_address',
                    'latitude',
                    'longitude',
                    'total_pon_ports',
                    'status',
                ])
                ->where('tenant_id', $tenantId)
                ->where('pop_id', $pop->id)
                ->orderBy('id')
                ->get();
        } elseif ($oltId !== null) {
            /** @var Olt|null $olt */
            $olt = Olt::withoutGlobalScopes()
                ->select([
                    'id',
                    'olt_id',
                    'tenant_id',
                    'pop_id',
                    'name',
                    'vendor',
                    'ip_address',
                    'latitude',
                    'longitude',
                    'total_pon_ports',
                    'status',
                ])
                ->where('tenant_id', $tenantId)
                ->where('id', $oltId)
                ->first();

            if ($olt === null) {
                return null;
            }

            $targetType = 'olt';
            $target = $this->formatOlt($olt);
            $olts = collect([$olt]);
        } else {
            return null;
        }

        $oltIds = $olts->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $splitters = $oltIds === []
            ? collect()
            : Splitter::withoutGlobalScopes()
                ->select([
                    'id',
                    'splitter_id',
                    'tenant_id',
                    'olt_record_id',
                    'pon_port',
                    'distribution_box_id',
                    'code',
                    'name',
                    'split_ratio',
                    'total_ports',
                    'used_ports',
                    'latitude',
                    'longitude',
                    'status',
                ])
                ->where('tenant_id', $tenantId)
                ->whereIn('olt_record_id', $oltIds)
                ->orderBy('id')
                ->get();

        $splitterIds = $splitters->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $affectedCounts = [
            'total' => 0,
            'active' => 0,
            'suspended' => 0,
            'other' => 0,
        ];

        $subscribersList = [];
        $totalSubscribers = 0;

        if ($oltIds !== [] || $splitterIds !== []) {
            $baseSubscriberQuery = Subscriber::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where(function ($q) use ($oltIds, $splitterIds): void {
                    if ($oltIds !== []) {
                        $q->whereIn('olt_record_id', $oltIds);
                    }
                    if ($splitterIds !== []) {
                        $q->orWhereIn('splitter_id', $splitterIds);
                    }
                });

            $aggregate = (clone $baseSubscriberQuery)
                ->select([
                    DB::raw('COUNT(*) AS total'),
                    DB::raw("SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active"),
                    DB::raw("SUM(CASE WHEN status = 'suspended' THEN 1 ELSE 0 END) AS suspended"),
                ])
                ->first();

            $totalSubscribers = (int) ($aggregate->total ?? 0);
            $activeCount = (int) ($aggregate->active ?? 0);
            $suspendedCount = (int) ($aggregate->suspended ?? 0);

            $affectedCounts = [
                'total' => $totalSubscribers,
                'active' => $activeCount,
                'suspended' => $suspendedCount,
                'other' => max($totalSubscribers - $activeCount - $suspendedCount, 0),
            ];

            $subscriberRows = (clone $baseSubscriberQuery)
                ->select([
                    'subscriber_id',
                    'tenant_id',
                    'username',
                    'phone_number',
                    'status',
                    'olt_record_id',
                    'splitter_id',
                    'latitude',
                    'longitude',
                ])
                ->orderBy('subscriber_id')
                ->forPage($page, $perPage)
                ->get();

            $subscribersList = $subscriberRows
                ->map(fn (Subscriber $s): array => $this->formatSubscriber($s))
                ->values()
                ->all();
        }

        $lastPage = max((int) ceil($totalSubscribers / $perPage), 1);

        return [
            'mode' => 'read_only',
            'tenant_id' => $tenantId,
            'target_type' => $targetType,
            'target' => $target,
            'affected_counts' => array_merge($affectedCounts, [
                'olts' => $olts->count(),
                'splitters' => $splitters->count(),
            ]),
            'affected_olts' => $olts->map(fn (Olt $o): array => $this->formatOlt($o))->values()->all(),
            'affected_splitters' => $splitters->map(fn (Splitter $s): array => $this->formatSplitter($s))->values()->all(),
            'affected_subscribers' => $subscribersList,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $totalSubscribers,
                'last_page' => $lastPage,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatPop(Pop $pop): array
    {
        return [
            'id' => (int) $pop->id,
            'pop_id' => (string) $pop->pop_id,
            'code' => (string) $pop->code,
            'name' => (string) $pop->name,
            'zone_id' => $pop->zone_id !== null ? (int) $pop->zone_id : null,
            'address' => $pop->address,
            'latitude' => $this->formatCoord($pop->latitude),
            'longitude' => $this->formatCoord($pop->longitude),
            'status' => (string) $pop->status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatOlt(Olt $olt): array
    {
        return [
            'id' => (int) $olt->id,
            'olt_id' => (string) $olt->olt_id,
            'pop_id' => $olt->pop_id !== null ? (int) $olt->pop_id : null,
            'name' => (string) $olt->name,
            'vendor' => $olt->vendor,
            'ip_address' => $olt->ip_address,
            'latitude' => $this->formatCoord($olt->latitude),
            'longitude' => $this->formatCoord($olt->longitude),
            'total_pon_ports' => $olt->total_pon_ports !== null ? (int) $olt->total_pon_ports : null,
            'status' => (string) ($olt->status ?? 'active'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatSplitter(Splitter $splitter): array
    {
        return [
            'id' => (int) $splitter->id,
            'splitter_id' => (string) $splitter->splitter_id,
            'olt_record_id' => (int) $splitter->olt_record_id,
            'pon_port' => $splitter->pon_port,
            'distribution_box_id' => $splitter->distribution_box_id !== null ? (int) $splitter->distribution_box_id : null,
            'code' => (string) $splitter->code,
            'name' => (string) $splitter->name,
            'split_ratio' => (string) $splitter->split_ratio,
            'total_ports' => (int) $splitter->total_ports,
            'used_ports' => (int) $splitter->used_ports,
            'latitude' => $this->formatCoord($splitter->latitude),
            'longitude' => $this->formatCoord($splitter->longitude),
            'status' => (string) $splitter->status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatFiberPath(FiberPath $path): array
    {
        $geometry = is_array($path->geometry) ? $path->geometry : null;

        if ($geometry !== null && isset($geometry['coordinates']) && is_array($geometry['coordinates'])) {
            $geometry['coordinates'] = array_map(
                fn (mixed $pair): mixed => is_array($pair)
                    ? array_map(fn (mixed $coord): ?string => $this->formatCoord($coord), array_values($pair))
                    : $pair,
                $geometry['coordinates']
            );
        }

        return [
            'id' => (int) $path->id,
            'fiber_path_id' => (string) $path->fiber_path_id,
            'code' => (string) $path->code,
            'name' => (string) $path->name,
            'path_type' => (string) $path->path_type,
            'source_type' => (string) $path->source_type,
            'source_id' => (int) $path->source_id,
            'target_type' => (string) $path->target_type,
            'target_id' => (int) $path->target_id,
            'geometry' => $geometry,
            'length_meters' => $path->length_meters !== null ? (string) $path->length_meters : null,
            'fiber_cores' => $path->fiber_cores !== null ? (int) $path->fiber_cores : null,
            'status' => (string) $path->status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatSubscriber(Subscriber $subscriber): array
    {
        return [
            'subscriber_id' => (string) $subscriber->subscriber_id,
            'username' => (string) $subscriber->username,
            'phone_masked' => $this->maskPhone($subscriber->phone_number),
            'status' => (string) $subscriber->status,
            'olt_record_id' => $subscriber->olt_record_id !== null ? (int) $subscriber->olt_record_id : null,
            'splitter_id' => $subscriber->splitter_id !== null ? (int) $subscriber->splitter_id : null,
            'latitude' => $this->formatCoord($subscriber->latitude),
            'longitude' => $this->formatCoord($subscriber->longitude),
        ];
    }

    private function formatCoord(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }

    private function maskPhone(?string $phone): ?string
    {
        if ($phone === null || $phone === '') {
            return null;
        }

        $trimmed = trim($phone);
        $len = strlen($trimmed);

        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        if ($len <= 7) {
            return substr($trimmed, 0, 2).str_repeat('*', $len - 4).substr($trimmed, -2);
        }

        return substr($trimmed, 0, 3).str_repeat('*', $len - 7).substr($trimmed, -4);
    }
}
