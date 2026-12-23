<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\AnycastNode;
use App\Models\Branch;
use App\Models\DeviceMetric;
use App\Models\DistributionBox;
use App\Models\NetworkAlarm;
use App\Models\NetworkDevice;
use App\Models\Olt;
use App\Models\Onu;
use App\Models\Subzone;
use App\Models\Zone;
use App\Services\Radius\AnycastRadiusTopologyService;
use App\Services\Rbac\RbacService;
use Carbon\Carbon;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Tabs;
use Filament\Forms\Components\Tabs\Tab;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\ActionGroup;
use Filament\Tables\Actions\BulkAction;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * P0-1 / Defect C: NOC Command Center Filament Page
 *
 * Unified Filament page for Network Operations Center at /admin/noc
 * Features:
 * - Interactive Network Topology (Anycast RADIUS mesh, OLT/ONU tree, Network Devices)
 * - GIS/GPS Map (Subzones, Branches, Distribution Boxes, OLTs with lat/long)
 * - Diagram Menu #10: Multi-layer network diagrams
 * - Real-time telemetry strip (via NocTelemetryStripWidget)
 * - Alarm correlation & root cause view
 */
class NocCommandCenter extends Page implements HasForms, HasTable
{
    use InteractsWithForms;
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-signal';

    protected static ?string $navigationGroup = 'Network Operations';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'NOC Command Center';

    protected static ?string $slug = 'noc';

    protected static bool $shouldRegisterNavigation = true;

    public ?array $topologyData = [];

    public ?string $selectedTab = 'topology';

    public ?string $selectedRegion = null;

    public ?string $selectedSeverity = null;

    /**
     * Fail-closed role and tenant access gate for the NOC Command Center.
     */
    public static function canAccess(): bool
    {
        $user = auth()->user();
        if ($user === null) {
            return false;
        }

        $rbac = app(RbacService::class);
        $role = $rbac->normalizeRole($user->role);

        if ($role === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        if (! in_array($role, [
            RbacService::ROLE_TENANT_ADMIN,
            RbacService::ROLE_NOC_ENGINEER,
        ], true)) {
            return false;
        }

        return $user->tenant_id !== null;
    }

    public function mount(): void
    {
        $this->loadTopologyData();
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            Tabs::make('noc_tabs')
                ->tabs([
                    Tab::make('topology')
                        ->label('Network Topology')
                        ->icon('heroicon-o-share')
                        ->schema([
                            Select::make('region')
                                ->label('Region Filter')
                                ->options($this->getRegionOptions())
                                ->placeholder('All Regions')
                                ->live()
                                ->afterStateUpdated(fn ($state) => $this->selectedRegion = $state),
                        ]),
                    Tab::make('gis_map')
                        ->label('GIS / GPS Map')
                        ->icon('heroicon-o-map')
                        ->schema([
                            Select::make('layer')
                                ->label('Map Layer')
                                ->options([
                                    'subzones' => 'Subzones',
                                    'branches' => 'Branches',
                                    'distribution_boxes' => 'Distribution Boxes',
                                    'olts' => 'OLTs',
                                    'onus' => 'ONUs',
                                    'all' => 'All Layers',
                                ])
                                ->default('all')
                                ->live(),
                        ]),
                    Tab::make('diagrams')
                        ->label('Diagram Menu #10')
                        ->icon('heroicon-o-squares-2x2')
                        ->schema([
                            Select::make('diagram_type')
                                ->label('Diagram Type')
                                ->options([
                                    'anycast_mesh' => 'Anycast RADIUS Mesh',
                                    'olt_onu_tree' => 'OLT/ONU Tree Topology',
                                    'network_device_mesh' => 'Network Device Mesh',
                                    'geographic_hierarchy' => 'Geographic Hierarchy (Zone→Subzone→Branch→Box)',
                                    'alarm_correlation' => 'Alarm Correlation Tree',
                                    'fiber_span_topology' => 'Fiber Span Topology',
                                ])
                                ->default('anycast_mesh')
                                ->live(),
                        ]),
                    Tab::make('alarms')
                        ->label('Alarms & Events')
                        ->icon('heroicon-o-exclamation-triangle')
                        ->schema([
                            Select::make('severity')
                                ->label('Severity Filter')
                                ->options([
                                    'critical' => 'Critical',
                                    'major' => 'Major',
                                    'minor' => 'Minor',
                                    'warning' => 'Warning',
                                ])
                                ->placeholder('All Severities')
                                ->live()
                                ->afterStateUpdated(fn ($state) => $this->selectedSeverity = $state),
                        ]),
                ])
                ->default('topology')
                ->persistTabInQueryString()
                ->columnSpanFull(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query($this->getAlarmQuery())
            ->heading('Active Network Alarms')
            ->columns([
                TextColumn::make('alarm_id')
                    ->label('ID')
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('device.name')
                    ->label('Device')
                    ->searchable()
                    ->sortable()
                    ->placeholder('N/A'),

                TextColumn::make('onu.serial_number')
                    ->label('ONU')
                    ->searchable()
                    ->sortable()
                    ->placeholder('N/A')
                    ->toggleable(isToggledHiddenByDefault: true),

                BadgeColumn::make('alarm_type')
                    ->label('Type')
                    ->colors([
                        'danger' => ['los', 'link_down', 'device_down', 'critical'],
                        'warning' => ['high_latency', 'packet_loss', 'degraded', 'warning'],
                        'info' => ['configuration_change', 'threshold_crossed'],
                        'success' => ['recovery', 'clear'],
                    ])
                    ->formatStateUsing(fn (string $state): string => ucfirst(str_replace('_', ' ', $state))),

                BadgeColumn::make('severity')
                    ->label('Severity')
                    ->colors([
                        'danger' => 'critical',
                        'warning' => ['major', 'minor'],
                        'info' => 'warning',
                        'success' => 'clear',
                    ]),

                BadgeColumn::make('is_root_cause')
                    ->label('Root Cause')
                    ->colors([
                        'danger' => true,
                        'gray' => false,
                    ])
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Yes' : 'No')
                    ->icon(fn (bool $state): string => $state ? 'heroicon-o-exclamation-circle' : 'heroicon-o-minus-circle'),

                TextColumn::make('detected_at')
                    ->label('Detected')
                    ->dateTime('M j, Y H:i:s')
                    ->sortable(),

                TextColumn::make('cleared_at')
                    ->label('Cleared')
                    ->dateTime('M j, Y H:i:s')
                    ->placeholder('Active')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('severity')
                    ->options([
                        'critical' => 'Critical',
                        'major' => 'Major',
                        'minor' => 'Minor',
                        'warning' => 'Warning',
                    ]),
                SelectFilter::make('alarm_type')
                    ->options(NetworkAlarm::distinct()->pluck('alarm_type', 'alarm_type')->toArray()),
            ])
            ->actions([
                Action::make('view_details')
                    ->label('Details')
                    ->icon('heroicon-o-eye')
                    ->action(function (NetworkAlarm $record): void {
                        Notification::make()
                            ->title("Alarm #{$record->alarm_id}: {$record->alarm_type}")
                            ->body(sprintf(
                                'Severity: %s | Status: %s | Root cause: %s | Detected: %s',
                                $record->severity,
                                $record->status,
                                $record->is_root_cause ? 'Yes' : 'No',
                                $record->detected_at ? (string) $record->detected_at : 'N/A',
                            ))
                            ->info()
                            ->send();
                    }),
                Action::make('acknowledge')
                    ->label('Acknowledge')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->action(fn (NetworkAlarm $record) => $this->acknowledgeAlarm($record))
                    ->visible(fn (NetworkAlarm $record) => $record->status === 'active'),
            ])
            ->bulkActions([
                ActionGroup::make([
                    BulkAction::make('bulk_acknowledge')
                        ->label('Acknowledge Selected')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->action(fn (Collection $records) => $this->bulkAcknowledge($records)),
                ]),
            ])
            ->defaultSort('detected_at', 'desc')
            ->paginated([10, 25, 50]);
    }

    public function render(): View
    {
        return view('filament.pages.noc-command-center');
    }

    /**
     * Load all topology data for the NOC dashboard.
     */
    protected function loadTopologyData(): void
    {
        $anycastService = app(AnycastRadiusTopologyService::class);

        $this->topologyData = [
            'anycast' => $anycastService->getTopologyStatus(),
            'network_devices' => $this->getNetworkDevicesWithMetrics(),
            'olts' => $this->getOltsWithOnus(),
            'alarms_summary' => $this->getAlarmsSummary(),
            'gis_data' => $this->getGisData(),
        ];
    }

    /**
     * Get network devices with latest metrics.
     *
     * @return Collection<int, array{device_id: string|null, name: string, device_type: string|null, ip_address: string|null, status: string, last_polled_at: Carbon|null, icmp_latency_ms: float|null, packet_loss_percent: float|null, cpu_utilization_percent: float|null, ram_utilization_percent: float|null}>
     */
    protected function getNetworkDevicesWithMetrics(): Collection
    {
        return NetworkDevice::with(['metrics' => function ($query) {
            $query->latest('polled_at')->limit(1);
        }])
            ->get()
            ->map(function (NetworkDevice $device): array {
                /** @var DeviceMetric|null $latestMetric */
                $latestMetric = $device->metrics->first();

                return [
                    'device_id' => $device->device_id,
                    'name' => $device->name,
                    'device_type' => $device->device_type,
                    'ip_address' => $device->ip_address,
                    'status' => $device->status,
                    'last_polled_at' => $device->last_polled_at,
                    'icmp_latency_ms' => $latestMetric?->icmp_latency_ms,
                    'packet_loss_percent' => $latestMetric?->packet_loss_percent,
                    'cpu_utilization_percent' => $latestMetric?->cpu_utilization_percent,
                    'ram_utilization_percent' => $latestMetric?->ram_utilization_percent,
                ];
            });
    }

    /**
     * Get OLTs with ONU counts and status.
     *
     * @return Collection<int, array{id: int, olt_id: string, name: string, vendor: string|null, ip_address: string|null, status: string, active_onus: int, total_onus: int, utilization_pct: float}>
     */
    protected function getOltsWithOnus(): Collection
    {
        /** @var Collection<int, array{id: int, olt_id: string, name: string, vendor: string|null, ip_address: string|null, status: string, active_onus: int, total_onus: int, utilization_pct: float}> $result */
        $result = new Collection;

        $olts = Olt::withCount(['onuses as active_onus_count' => fn (Builder $q) => $q->where('status', 'provisioned')])
            ->withCount(['onuses as total_onus_count'])
            ->get();

        foreach ($olts as $olt) {
            $activeOnus = (int) $olt->getAttribute('active_onus_count');
            $totalOnus = (int) $olt->getAttribute('total_onus_count');

            $result->push([
                'id' => (int) $olt->id,
                'olt_id' => (string) ($olt->olt_id ?? ''),
                'name' => (string) $olt->name,
                'vendor' => $olt->vendor,
                'ip_address' => $olt->ip_address,
                'status' => (string) $olt->status,
                'active_onus' => $activeOnus,
                'total_onus' => $totalOnus,
                'utilization_pct' => $totalOnus > 0
                    ? round(($activeOnus / $totalOnus) * 100, 1)
                    : 0.0,
            ]);
        }

        return $result;
    }

    /**
     * Get alarms summary for dashboard stats.
     */
    protected function getAlarmsSummary(): array
    {
        $activeAlarms = NetworkAlarm::whereNull('cleared_at')->get();

        return [
            'total_active' => $activeAlarms->count(),
            'critical' => $activeAlarms->where('severity', 'critical')->count(),
            'major' => $activeAlarms->where('severity', 'major')->count(),
            'minor' => $activeAlarms->where('severity', 'minor')->count(),
            'warning' => $activeAlarms->where('severity', 'warning')->count(),
            'root_causes' => $activeAlarms->where('is_root_cause', true)->count(),
        ];
    }

    /**
     * Get GIS data for map rendering.
     */
    protected function getGisData(): array
    {
        return [
            'zones' => Zone::select('zone_id', 'code', 'name', 'latitude', 'longitude', 'status')
                ->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->get(),

            'subzones' => Subzone::select('subzone_id', 'zone_id', 'code', 'name', 'latitude', 'longitude', 'status')
                ->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->get(),

            'branches' => Branch::select('branch_id', 'subzone_id', 'code', 'name', 'latitude', 'longitude', 'status')
                ->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->get(),

            'distribution_boxes' => DistributionBox::select('box_id', 'branch_id', 'code', 'name', 'latitude', 'longitude', 'status', 'total_ports', 'used_ports', 'reserved_ports')
                ->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->get(),

            'olts' => Olt::select('id', 'olt_id', 'name', 'vendor', 'ip_address', 'status')
                ->get()
                ->map(function ($olt) {
                    // Note: OLTs don't have lat/long directly, but we can associate via zone/branch
                    return $olt;
                }),

            'onus' => Onu::select('onu_id', 'serial_number', 'olt_id', 'status', 'rx_power_dbm', 'tx_power_dbm')
                ->where('status', 'provisioned')
                ->limit(500)
                ->get(),
        ];
    }

    /**
     * Get region options for Anycast filter.
     */
    protected function getRegionOptions(): array
    {
        return AnycastNode::distinct()->pluck('region', 'region')
            ->mapWithKeys(fn ($region) => [$region => ucfirst($region)])
            ->toArray();
    }

    /**
     * Get filtered alarm query based on selected severity.
     */
    protected function getAlarmQuery(): Builder
    {
        $query = NetworkAlarm::with(['device', 'onu'])
            ->whereNull('cleared_at')
            ->latest('detected_at');

        $user = auth()->user();
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }

        if (app(RbacService::class)->normalizeRole($user->role) !== RbacService::ROLE_SUPER_ADMIN) {
            if ($user->tenant_id === null) {
                return $query->whereRaw('1 = 0');
            }
            $query->where('tenant_id', (int) $user->tenant_id);
        }

        if ($this->selectedSeverity) {
            $query->where('severity', $this->selectedSeverity);
        }

        return $query;
    }

    /**
     * Acknowledge a single alarm.
     */
    protected function acknowledgeAlarm(NetworkAlarm $alarm): void
    {
        abort_unless(self::canAccess(), 403);

        $user = auth()->user();
        if ($user !== null && app(RbacService::class)->normalizeRole($user->role) !== RbacService::ROLE_SUPER_ADMIN) {
            abort_unless($user->tenant_id !== null && (int) $user->tenant_id === (int) $alarm->tenant_id, 403);
        }

        $alarm->update([
            'status' => 'acknowledged',
            'cleared_at' => now(),
        ]);

        Notification::make()
            ->title('Alarm Acknowledged')
            ->body("Alarm {$alarm->alarm_id} has been acknowledged.")
            ->success()
            ->send();

        $this->loadTopologyData();
    }

    /**
     * Bulk acknowledge alarms.
     */
    protected function bulkAcknowledge(Collection $alarms): void
    {
        abort_unless(self::canAccess(), 403);

        $user = auth()->user();
        if ($user !== null && app(RbacService::class)->normalizeRole($user->role) !== RbacService::ROLE_SUPER_ADMIN) {
            $tenantId = $user->tenant_id;
            $alarms = $tenantId === null
                ? collect()
                : $alarms->filter(fn (NetworkAlarm $alarm): bool => (int) $alarm->tenant_id === (int) $tenantId);
        }

        $count = $alarms->count();
        $alarms->each->update([
            'status' => 'acknowledged',
            'cleared_at' => now(),
        ]);

        Notification::make()
            ->title('Alarms Acknowledged')
            ->body("{$count} alarm(s) have been acknowledged.")
            ->success()
            ->send();

        $this->loadTopologyData();
    }

    /**
     * Get topology data for Livewire/JavaScript consumption.
     */
    public function getTopologyDataProperty(): array
    {
        return $this->topologyData ?? [];
    }
}
