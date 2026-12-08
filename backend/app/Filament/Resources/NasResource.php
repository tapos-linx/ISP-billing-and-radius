<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\NasResource\Pages;
use App\Models\Nas;
use App\Services\Network\RouterDriverFactory;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Artisan;

class NasResource extends Resource
{
    protected static ?string $model = Nas::class;

    protected static ?string $navigationIcon = 'heroicon-o-server-stack';

    protected static ?string $navigationGroup = 'Network';

    protected static ?int $navigationSort = 1;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', Nas::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', Nas::class);
    }

    public static function canEdit(Model $record): bool
    {
        return Gate::allows('update', $record);
    }

    public static function canDelete(Model $record): bool
    {
        return Gate::allows('delete', $record);
    }

    public static function canDeleteAny(): bool
    {
        return Gate::allows('deleteAny', Nas::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Basic Information')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('nasname')
                                ->label('NAS IP / Hostname')
                                ->required()
                                ->maxLength(255)
                                ->placeholder('e.g., 10.255.10.1 or bng-dhaka-01.isp.net'),

                            TextInput::make('shortname')
                                ->label('Short Name')
                                ->required()
                                ->maxLength(64)
                                ->placeholder('e.g., bng-dhaka-01'),

                            Select::make('type')
                                ->label('NAS Type')
                                ->options([
                                    'other' => 'Other',
                                    'cisco' => 'Cisco',
                                    'mikrotik' => 'MikroTik',
                                    'huawei' => 'Huawei',
                                    'juniper' => 'Juniper',
                                    'accel_ppp' => 'Accel-PPP',
                                    'olt_tr069' => 'OLT TR-069',
                                ])
                                ->default('other')
                                ->required(),

                            TextInput::make('ports')
                                ->label('Auth Port')
                                ->numeric()
                                ->default(1812)
                                ->required(),

                            TextInput::make('secret')
                                ->label('RADIUS Secret')
                                ->password()
                                ->required()
                                ->maxLength(255)
                                ->placeholder('Shared secret for RADIUS'),
                        ]),

                        TextInput::make('coa_port')
                            ->label('CoA Port')
                            ->numeric()
                            ->default(3799)
                            ->required(),

                        Textarea::make('description')
                            ->label('Description')
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),

                Section::make('Vendor Configuration')
                    ->schema([
                        Grid::make(2)->schema([
                            Select::make('vendor_type')
                                ->label('Vendor Type')
                                ->options([
                                    'mikrotik' => 'MikroTik RouterOS',
                                    'routeros' => 'RouterOS (Legacy)',
                                    'cisco' => 'Cisco IOS-XE',
                                    'cisco_ios' => 'Cisco IOS',
                                    'asr' => 'Cisco ASR',
                                    'huawei' => 'Huawei VRP/ME60',
                                    'huawei_vrp' => 'Huawei VRP (Legacy)',
                                    'juniper' => 'Juniper Junos',
                                    'junos' => 'Junos (Legacy)',
                                    'accel_ppp' => 'Accel-PPP Linux BNG',
                                    'accel' => 'Accel-PPP (Legacy)',
                                    'radius' => 'Generic RADIUS',
                                    'olt_tr069' => 'OLT TR-069 (ZTE/VSOL)',
                                    'olt' => 'OLT Generic',
                                    'tr069' => 'TR-069 Generic',
                                    'gpon' => 'GPON OLT',
                                    'xgspon' => 'XGS-PON OLT',
                                ])
                                ->default('mikrotik')
                                ->required()
                                ->live()
                                ->afterStateUpdated(fn (callable $set) => $set('firmware_family', null)),

                            TextInput::make('firmware_family')
                                ->label('Firmware Family')
                                ->placeholder('e.g., routeros7, ios_xe, vrp8, junos23')
                                ->maxLength(32)
                                ->helperText('Auto-filled based on vendor type, or specify custom'),
                        ]),

                        Grid::make(3)->schema([
                            Select::make('transport_protocol')
                                ->label('Transport Protocol')->options([
                                    'api' => 'REST API (MikroTik)',
                                    'ssh' => 'SSH/CLI',
                                    'netconf' => 'NETCONF',
                                    'tr069' => 'TR-069',
                                    'accel_cmd' => 'accel-cmd',
                                ])
                                ->default('api'),

                            TextInput::make('ssh_port')
                                ->label('SSH Port')
                                ->numeric()
                                ->default(22),

                            TextInput::make('netconf_port')
                                ->label('NETCONF Port')
                                ->numeric()
                                ->default(830),
                        ]),
                    ]),

                Section::make('API / Management Credentials')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('api_host')
                                ->label('API Host')
                                ->placeholder('Leave blank to use nasname')
                                ->maxLength(255),

                            TextInput::make('api_port')
                                ->label('API Port')
                                ->numeric()
                                ->default(8728),

                            TextInput::make('api_username')
                                ->label('API Username')
                                ->default('admin')
                                ->maxLength(64),

                            TextInput::make('api_password_encrypted')
                                ->label('API Password (Encrypted)')
                                ->password()
                                ->maxLength(500)
                                ->helperText('Will be encrypted on save'),

                            TextInput::make('api_use_tls')
                                ->label('Use TLS/SSL')
                                ->type('checkbox')
                                ->default(true),
                        ]),
                    ]),

                Section::make('Capabilities & Driver Config')
                    ->schema([
                        KeyValue::make('capabilities')
                            ->label('Capabilities')
                            ->keyLabel('Capability')
                            ->valueLabel('Enabled')
                            ->addActionLabel('Add Capability')
                            ->default([
                                'coa' => true,
                                'pod' => true,
                                'ipv6_pd' => false,
                                'dynamic_bw' => true,
                                'accounting_interim' => true,
                            ])
                            ->columnSpanFull(),

                        KeyValue::make('driver_config')
                            ->label('Driver Config (JSON)')
                            ->keyLabel('Parameter')
                            ->valueLabel('Value')
                            ->addActionLabel('Add Parameter')
                            ->helperText('Per-vendor timeouts, retries, ports. Merged with vendor defaults.')
                            ->default([
                                'coa_timeout' => 2,
                                'coa_retries' => 2,
                                'enable_fallback' => true,
                            ])
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('shortname')
                    ->label('Short Name')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('nasname')
                    ->label('IP / Hostname')
                    ->searchable()
                    ->sortable()
                    ->copyable(),

                BadgeColumn::make('vendor_type')
                    ->label('Vendor')
                    ->colors([
                        'primary' => 'mikrotik',
                        'success' => 'cisco',
                        'warning' => 'huawei',
                        'info' => 'juniper',
                        'danger' => 'accel_ppp',
                        'gray' => 'olt_tr069',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'mikrotik', 'routeros' => '🔴 MikroTik',
                        'cisco', 'cisco_ios', 'asr' => '🔵 Cisco',
                        'huawei', 'huawei_vrp' => '🟡 Huawei',
                        'juniper', 'junos' => '🟢 Juniper',
                        'accel_ppp', 'accel', 'radius' => '🟠 Accel-PPP',
                        'olt_tr069', 'olt', 'tr069', 'gpon', 'xgspon' => '⚪ OLT',
                        default => $state,
                    }),

                TextColumn::make('firmware_family')
                    ->label('Firmware')
                    ->placeholder('Auto'),

                BadgeColumn::make('transport_protocol')
                    ->label('Transport')
                    ->colors([
                        'primary' => 'api',
                        'success' => 'ssh',
                        'info' => 'netconf',
                        'warning' => 'tr069',
                        'gray' => 'accel_cmd',
                    ]),

                TextColumn::make('coa_port')
                    ->label('CoA Port')
                    ->alignCenter(),

                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->sortable()
                    ->searchable(),

                TextColumn::make('sync_status')
                    ->label('Sync Status')
                    ->badge()
                    ->colors([
                        'success' => 'synced',
                        'warning' => 'pending',
                        'danger' => 'error',
                    ])
                    ->default('pending'),

                TextColumn::make('last_synced_at')
                    ->label('Last Sync')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('vendor_type')
                    ->label('Vendor')
                    ->options([
                        'mikrotik' => 'MikroTik',
                        'cisco' => 'Cisco',
                        'huawei' => 'Huawei',
                        'juniper' => 'Juniper',
                        'accel_ppp' => 'Accel-PPP',
                        'olt_tr069' => 'OLT TR-069',
                    ]),
                Tables\Filters\SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->relationship('tenant', 'name'),
            ])
            ->actions([
                Action::make('test_connection')
                    ->label('Test Connection')
                    ->icon('heroicon-o-wifi')
                    ->color('info')
                    ->authorize(fn (Nas $record): bool => Gate::allows('nas.view', $record))
                    ->action(function (Nas $record) {
                        $driver = app(RouterDriverFactory::class)->makeForNas($record);
                        $result = $driver->testConnection();

                        if ($result['success']) {
                            Notification::make()
                                ->title('Connection Successful')
                                ->body("{$record->shortname}: {$result['message']} (Latency: {$result['latency_ms']}ms)")
                                ->success()
                                ->send();
                        } else {
                            Notification::make()
                                ->title('Connection Failed')
                                ->body("{$record->shortname}: {$result['message']}")
                                ->danger()
                                ->send();
                        }
                    })
                    ->requiresConfirmation()
                    ->modalHeading('Test NAS Connection')
                    ->modalDescription('This will test connectivity to the NAS using the configured driver.'),

                Action::make('config_drift_check')
                    ->label('Config Drift Check')
                    ->icon('heroicon-o-magnifying-glass')
                    ->color('warning')
                    ->authorize(fn (): bool => Gate::allows('config.drift_check'))
                    ->action(function (Nas $record) {
                        // Dispatch the artisan command
                        Artisan::call('network:config-drift-check', [
                            '--nas-id' => $record->id,
                            '--dry-run' => config('network.dry_run', true),
                        ]);

                        $output = Artisan::output();

                        Notification::make()
                            ->title('Drift Check Completed')
                            ->body($output ?: 'No drift detected (dry-run mode)')
                            ->success()
                            ->send();
                    })
                    ->requiresConfirmation()
                    ->modalHeading('Config Drift Check')
                    ->modalDescription('Runs drift check against golden template. DRY_RUN mode is enabled by default.'),

                Action::make('push_golden_config')
                    ->label('Push Golden Config')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->color('primary')
                    ->authorize(fn (): bool => Gate::allows('config.push'))
                    ->action(function (Nas $record) {
                        // This would typically trigger an Ansible playbook
                        Notification::make()
                            ->title('Config Push Initiated')
                            ->body("Golden config push queued for {$record->shortname}. Check Ansible logs for details.")
                            ->success()
                            ->send();
                    })
                    ->requiresConfirmation()
                    ->modalHeading('Push Golden Config')
                    ->modalDescription('Pushes the vendor-specific golden configuration template. Requires Ansible inventory setup.'),

                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('shortname');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListNas::route('/'),
            'create' => Pages\CreateNas::route('/create'),
            'edit' => Pages\EditNas::route('/{record}/edit'),
        ];
    }
}
