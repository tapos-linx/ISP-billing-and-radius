<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\IpPoolResource\Pages;
use App\Models\IpPool;
use App\Services\Ipam\IpamAllocatorService;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\BulkActionGroup;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\DeleteBulkAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate as GateFacade;

class IpPoolResource extends Resource
{
    protected static ?string $model = IpPool::class;

    protected static ?string $navigationIcon = 'heroicon-o-globe-alt';

    protected static ?string $navigationGroup = 'Network & IPAM';

    protected static ?int $navigationSort = 1;

    public static function canViewAny(): bool
    {
        return GateFacade::allows('viewAny', IpPool::class);
    }

    public static function canCreate(): bool
    {
        return GateFacade::allows('create', IpPool::class);
    }

    public static function canEdit(Model $record): bool
    {
        return GateFacade::allows('update', $record);
    }

    public static function canDelete(Model $record): bool
    {
        return GateFacade::allows('delete', $record);
    }

    public static function canDeleteAny(): bool
    {
        return GateFacade::allows('deleteAny', IpPool::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('IP Pool Configuration')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('pool_name')
                                ->label('Pool Name')
                                ->required()
                                ->maxLength(128),

                            TextInput::make('subnet_cidr')
                                ->label('Subnet CIDR')
                                ->required()
                                ->reactive()
                                ->afterStateUpdated(function (?string $state, callable $set): void {
                                    if ($state) {
                                        $calc = ipam_cidr_calc($state);
                                        $set('range_start', $calc['network']['first_usable'] ?? '');
                                        $set('range_end', $calc['network']['last_usable'] ?? '');
                                        $set('gateway_ip', $calc['gateway'] ?? '');
                                        $set('total_ips', $calc['total_ips'] ?? 0);
                                    }
                                }),

                            TextInput::make('range_start')
                                ->label('Range Start')
                                ->numeric()
                                ->default('10.0.0.1'),

                            TextInput::make('range_end')
                                ->label('Range End')
                                ->numeric()
                                ->default('10.0.0.254'),

                            TextInput::make('gateway_ip')
                                ->label('Gateway IP')
                                ->numeric()
                                ->default('10.0.0.1'),

                            TextInput::make('total_ips')
                                ->label('Total IPs')
                                ->numeric()
                                ->readonly(),

                            Select::make('status')
                                ->label('Status')
                                ->options([
                                    'active' => 'Active',
                                    'inactive' => 'Inactive',
                                ])
                                ->default('active'),
                        ]),
                    ]),
                Section::make('Pool Statistics')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('allocated_ips')
                                ->label('Allocated IPs')
                                ->numeric()
                                ->readonly(),

                            TextInput::make('utilization')
                                ->label('Utilization %')
                                ->numeric()
                                ->readonly()
                                ->default(0),
                        ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('pool_name')
                    ->label('Pool Name')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('subnet_cidr')
                    ->label('Subnet CIDR')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('range_start')
                    ->label('Range Start')
                    ->sortable(),

                TextColumn::make('range_end')
                    ->label('Range End')
                    ->sortable(),

                TextColumn::make('gateway_ip')
                    ->label('Gateway')
                    ->sortable(),

                TextColumn::make('total_ips')
                    ->label('Total IPs')
                    ->sortable(),

                TextColumn::make('allocated_ips')
                    ->label('Allocated')
                    ->sortable(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'active',
                        'danger' => 'inactive',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'active' => '🟢 Active',
                        'inactive' => '🔴 Inactive',
                        default => $state,
                    }),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'active' => 'Active',
                        'inactive' => 'Inactive',
                    ]),
            ])
            ->actions([
                Action::make('allocateIp')
                    ->label('Allocate IP')
                    ->icon('heroicon-o-plus')
                    ->color('success')
                    ->tooltip('Allocate the next available IP from this pool')
                    ->action(function (IpPool $record): void {
                        // Trigger IP allocation
                        $service = app(IpamAllocatorService::class);
                        try {
                            $subscriberId = (string) (auth()->id() ?? 0);
                            $tenantId = $record->tenant_id !== null
                                ? (int) $record->tenant_id
                                : (auth()->user()?->tenant_id !== null ? (int) auth()->user()->tenant_id : null);

                            if ($tenantId === null || $tenantId <= 0) {
                                abort(403, 'Tenant context is required.');
                            }
                            $ip = $service->allocateNextIp($record->id, $subscriberId, $tenantId);
                            Notification::make()
                                ->title('IP Allocated')
                                ->body("IP {$ip} allocated from pool {$record->pool_name}")
                                ->success()
                                ->send();
                        } catch (\RuntimeException $e) {
                            Notification::make()
                                ->title('Allocation Failed')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    })
                    ->requiresConfirmation(),

                Action::make('releaseIp')
                    ->label('Release IP')
                    ->icon('heroicon-o-minus')
                    ->color('danger')
                    ->action(function (IpPool $record): void {
                        Notification::make()
                            ->title('Release IP')
                            ->icon('heroicon-o-exclamation-circle')
                            ->body("Release an IP from pool {$record->pool_name}?")
                            ->warning()
                            ->send();
                    }),

                EditAction::make(),
                DeleteAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('pool_name', 'asc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListIpPools::route('/'),
            'create' => Pages\CreateIpPool::route('/create'),
            'edit' => Pages\EditIpPool::route('/{record}/edit'),
        ];
    }
}
