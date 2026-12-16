<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\OltDeviceResource\Pages;
use App\Models\OltDevice;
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

class OltDeviceResource extends Resource
{
    protected static ?string $model = OltDevice::class;

    protected static ?string $navigationIcon = 'heroicon-o-server-stack';

    protected static ?string $navigationGroup = 'Network';

    protected static ?int $navigationSort = 1;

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
            // SuperAdmin: remove tenant scope for full access
            return $query->withoutGlobalScope(TenantScope::class);
        }

        // Non-SuperAdmin: TenantScope is applied automatically
        return $query;
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('OltDevice Information')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('olt_device_id')
                                ->label('Olt Device ID')
                                ->required()
                                ->maxLength(64),

                            TextInput::make('olt_id')
                                ->label('Olt ID')
                                ->required()
                                ->maxLength(64),

                            TextInput::make('name')
                                ->label('Name')
                                ->required()
                                ->maxLength(255),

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

                            TextInput::make('ip_address')
                                ->label('IP Address')
                                ->required()
                                ->maxLength(45),

                            TextInput::make('management_port')
                                ->label('Management Port')
                                ->numeric()
                                ->default(161)
                                ->required(),

                            TextInput::make('auth_user')
                                ->label('Auth User')
                                ->maxLength(64),

                            TextInput::make('snmp_community')
                                ->label('SNMP Community')
                                ->password()
                                ->maxLength(128)
                                ->helperText('Encrypted at rest. Never displayed in plain text.'),

                            TextInput::make('auth_secret')
                                ->label('Auth Secret')
                                ->password()
                                ->maxLength(255)
                                ->helperText('Encrypted at rest. Never displayed in plain text.'),

                            Select::make('status')
                                ->label('Status')
                                ->options([
                                    'active' => 'Active',
                                    'provisioning' => 'Provisioning',
                                    'failed' => 'Failed',
                                    'maintenance' => 'Maintenance',
                                ])
                                ->default('active')
                                ->required(),
                        ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('olt_device_id')
                    ->label('Device ID')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('olt.name')
                    ->label('Parent OLT')
                    ->sortable()
                    ->searchable(),

                TextColumn::make('name')
                    ->label('Name')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                BadgeColumn::make('vendor')
                    ->label('Vendor')
                    ->colors([
                        'primary' => 'bdcom',
                        'success' => 'cdata',
                        'warning' => 'huawei',
                        'info' => 'vsol',
                        'danger' => 'zte',
                    ]),

                TextColumn::make('ip_address')
                    ->label('IP Address')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'active',
                        'warning' => 'provisioning',
                        'danger' => 'failed',
                    ]),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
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
                    ]),
                Tables\Filters\SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->relationship('tenant', 'name'),
            ])
            ->actions([
                Action::make('view_onus')
                    ->label('View Associated ONUs')
                    ->icon('heroicon-o-rectangle-stack')
                    ->color('info')
                    ->authorize(fn (OltDevice $record): bool => Gate::allows('view', $record))
                    ->action(function (OltDevice $record) {
                        // Navigate to ONUs related to this OLT device
                        // This will be implemented in the future
                    }),

                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('name');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOltDevices::route('/'),
            'create' => Pages\CreateOltDevice::route('/create'),
            'edit' => Pages\EditOltDevice::route('/{record}/edit'),
            'view' => Pages\ViewOltDevice::route('/{record}'),
        ];
    }
}
