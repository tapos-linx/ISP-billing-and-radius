<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\OnuResource\Pages;
use App\Models\Onu;
use App\Models\Scopes\TenantScope;
use App\Services\Rbac\RbacService;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class OnuResource extends Resource
{
    protected static ?string $model = Onu::class;

    protected static ?string $navigationIcon = 'heroicon-o-globe-alt';

    protected static ?string $navigationGroup = 'Network';

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        return auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public static function canEdit(Model $record): bool
    {
        return auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public static function canDelete(Model $record): bool
    {
        return auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public static function canDeleteAny(): bool
    {
        return auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        // SuperAdmin has global visibility; other roles are scoped to their tenant
        if (auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN) {
            return $query->withoutGlobalScope(TenantScope::class);
        }

        return $query;
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('ONU Information')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('onu_id')
                                ->label('ONU ID')
                                ->required()
                                ->maxLength(64),

                            TextInput::make('olt_id')
                                ->label('Olt ID')
                                ->required()
                                ->maxLength(64),

                            TextInput::make('serial_number')
                                ->label('Serial Number')
                                ->required()
                                ->maxLength(64),

                            Select::make('vendor')
                                ->label('Vendor')
                                ->options([
                                    'bdcom' => 'BDCOM',
                                    'cdata' => 'CDATA',
                                    'huawei' => 'Huawei',
                                    'vsol' => 'VSOL',
                                    'zte' => 'ZTE',
                                ])
                                ->required(),

                            TextInput::make('pon_port')
                                ->label('PON Port')
                                ->numeric()
                                ->required(),

                            Select::make('onu_index')
                                ->label('ONU Index')
                                ->options([
                                    1 => '1',
                                    2 => '2',
                                    3 => '3',
                                    4 => '4',
                                    5 => '5',
                                    6 => '6',
                                    7 => '7',
                                    8 => '8',
                                ])
                                ->required(),

                            Select::make('vlan_id')
                                ->label('VLAN ID')
                                ->options([
                                    10 => '10',
                                    20 => '20',
                                    30 => '30',
                                    40 => '40',
                                    50 => '50',
                                    100 => '100',
                                    200 => '200',
                                    300 => '300',
                                ])
                                ->required(),

                            Select::make('status')
                                ->label('Status')
                                ->options([
                                    'active' => 'Active',
                                    'provisioning' => 'Provisioning',
                                    'failed' => 'Failed',
                                    'maintenance' => 'Maintenance',
                                    'terminated' => 'Terminated',
                                ])
                                ->default('active')
                                ->required(),

                            TextInput::make('rx_power_dbm')
                                ->label('RX Power (dBm)')
                                ->numeric()
                                ->step(0.01)
                                ->nullable(),

                            TextInput::make('tx_power_dbm')
                                ->label('TX Power (dBm)')
                                ->numeric()
                                ->step(0.01)
                                ->nullable(),
                        ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('onu_id')
                    ->label('ONU ID')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('olt.name')
                    ->label('Parent OLT')
                    ->sortable()
                    ->searchable(),

                TextColumn::make('serial_number')
                    ->label('Serial Number')
                    ->searchable()
                    ->sortable(),

                BadgeColumn::make('vendor')
                    ->label('Vendor')
                    ->colors([
                        'primary' => 'bdcom',
                        'success' => 'cdata',
                        'warning' => 'huawei',
                        'info' => 'vsol',
                        'danger' => 'zte',
                    ]),

                TextColumn::make('pon_port')
                    ->label('PON Port')
                    ->alignCenter(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'active',
                        'warning' => 'provisioning',
                        'danger' => 'failed',
                        'secondary' => 'terminated',
                    ]),

                TextColumn::make('vlan_id')
                    ->label('VLAN ID')
                    ->alignCenter(),

                TextColumn::make('rx_power_dbm')
                    ->label('RX Power (dBm)')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('tx_power_dbm')
                    ->label('TX Power (dBm)')
                    ->numeric()
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('vendor')
                    ->label('Vendor')
                    ->options([
                        'bdcom' => 'BDCOM',
                        'cdata' => 'CDATA',
                        'huawei' => 'Huawei',
                        'vsol' => 'VSOL',
                        'zte' => 'ZTE',
                    ]),
                Tables\Filters\SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'active' => 'Active',
                        'provisioning' => 'Provisioning',
                        'failed' => 'Failed',
                        'maintenance' => 'Maintenance',
                        'terminated' => 'Terminated',
                    ]),
                Tables\Filters\SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->relationship('tenant', 'name'),
            ])
            ->actions([
                Action::make('provision')
                    ->label('Provision')
                    ->icon('heroicon-o-plus')
                    ->color('success')
                    ->authorize(fn (Onu $record): bool => Gate::allows('provision', $record))
                    ->action(function (Onu $record) {
                        // Provision ONU
                    }),

                Action::make('deprovision')
                    ->label('De-provision')
                    ->icon('heroicon-o-minus')
                    ->color('danger')
                    ->authorize(fn (Onu $record): bool => Gate::allows('deprovision', $record))
                    ->action(function (Onu $record) {
                        // De-provision ONU
                    }),

                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('onu_id');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOnus::route('/'),
            'create' => Pages\CreateOnu::route('/create'),
            'edit' => Pages\EditOnu::route('/{record}/edit'),
            'view' => Pages\ViewOnu::route('/{record}'),
            'provision' => Pages\ProvisionOnu::route('/provision'),
            'replacement' => Pages\OnuReplacementPage::route('/replacement'),
        ];
    }
}
