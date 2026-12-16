<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\DistributionBoxResource\Pages;
use App\Models\Branch;
use App\Models\DistributionBox;
use App\Services\Rbac\RbacService;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class DistributionBoxResource extends Resource
{
    protected static ?string $model = DistributionBox::class;

    protected static ?string $navigationIcon = 'heroicon-o-cube';

    protected static ?string $navigationGroup = 'Geographic Hierarchy';

    protected static ?int $navigationSort = 4;

    private static function isSuperAdmin(): bool
    {
        $user = auth()->user();
        if ($user === null) {
            return false;
        }

        return (new RbacService)->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }

    public static function canViewAny(): bool
    {
        return self::isSuperAdmin();
    }

    public static function canCreate(): bool
    {
        return self::isSuperAdmin();
    }

    public static function canEdit(Model $record): bool
    {
        return self::isSuperAdmin();
    }

    public static function canDelete(Model $record): bool
    {
        return self::isSuperAdmin();
    }

    public static function canDeleteAny(): bool
    {
        return self::isSuperAdmin();
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Distribution Box Information')
                    ->schema([
                        Grid::make(2)->schema([
                            Select::make('branch_id')
                                ->label('Parent Branch')
                                ->relationship('branch', 'name')
                                ->searchable()
                                ->preload()
                                ->required()
                                ->helperText('Select the parent branch'),

                            TextInput::make('code')
                                ->label('Box Code')
                                ->required()
                                ->maxLength(32)
                                ->unique(ignoreRecord: true)
                                ->placeholder('e.g., DB_MIRPUR_DHAN_001'),

                            TextInput::make('name')
                                ->label('Box Name')
                                ->required()
                                ->maxLength(128)
                                ->unique(ignoreRecord: true)
                                ->placeholder('e.g., Distribution Box 001'),

                            Select::make('box_type')
                                ->label('Box Type')
                                ->options([
                                    'fiber' => 'Fiber',
                                    'copper' => 'Copper',
                                    'hybrid' => 'Hybrid',
                                ])
                                ->default('fiber')
                                ->required(),

                            Select::make('status')
                                ->label('Status')
                                ->options([
                                    'active' => 'Active',
                                    'inactive' => 'Inactive',
                                    'maintenance' => 'Maintenance',
                                    'full' => 'Full',
                                ])
                                ->default('active')
                                ->required(),

                            TextInput::make('total_ports')
                                ->label('Total Ports')
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(10000)
                                ->default(0)
                                ->required()
                                ->helperText('Total capacity of ports in this box'),

                            TextInput::make('used_ports')
                                ->label('Used Ports')
                                ->numeric()
                                ->minValue(0)
                                ->default(0)
                                ->required()
                                ->helperText('Currently occupied ports'),

                            TextInput::make('reserved_ports')
                                ->label('Reserved Ports')
                                ->numeric()
                                ->minValue(0)
                                ->default(0)
                                ->required()
                                ->helperText('Reserved/blocked ports'),

                            TextInput::make('latitude')
                                ->label('Latitude')
                                ->numeric()
                                ->step(0.0000001)
                                ->minValue(-90)
                                ->maxValue(90),

                            TextInput::make('longitude')
                                ->label('Longitude')
                                ->numeric()
                                ->step(0.0000001)
                                ->minValue(-180)
                                ->maxValue(180),
                        ]),

                        Textarea::make('address')
                            ->label('Address')
                            ->rows(3)
                            ->columnSpanFull()
                            ->placeholder('Physical installation address'),

                        Textarea::make('notes')
                            ->label('Notes')
                            ->rows(3)
                            ->columnSpanFull()
                            ->placeholder('Installation notes, splice details, etc.'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('zone.code')
                    ->label('Zone')
                    ->searchable()
                    ->sortable()
                    ->badge()
                    ->color('gray'),

                TextColumn::make('subzone.code')
                    ->label('Subzone')
                    ->searchable()
                    ->sortable()
                    ->badge()
                    ->color('info'),

                TextColumn::make('branch.code')
                    ->label('Branch')
                    ->searchable()
                    ->sortable()
                    ->badge()
                    ->color('warning'),

                TextColumn::make('code')
                    ->label('Code')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->copyable(),

                TextColumn::make('name')
                    ->label('Name')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                BadgeColumn::make('box_type')
                    ->label('Type')
                    ->colors([
                        'primary' => 'fiber',
                        'warning' => 'copper',
                        'info' => 'hybrid',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'fiber' => '🔵 Fiber',
                        'copper' => '🟠 Copper',
                        'hybrid' => '🟣 Hybrid',
                        default => $state,
                    }),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'active',
                        'warning' => 'maintenance',
                        'danger' => 'inactive',
                        'dark' => 'full',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'active' => '🟢 Active',
                        'inactive' => '🔴 Inactive',
                        'maintenance' => '🟡 Maintenance',
                        'full' => '⚫ Full',
                        default => $state,
                    }),

                TextColumn::make('total_ports')
                    ->label('Total Ports')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('used_ports')
                    ->label('Used')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('reserved_ports')
                    ->label('Reserved')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('available_ports')
                    ->label('Available')
                    ->numeric()
                    ->sortable()
                    ->color(fn (int $state): string => $state <= 0 ? 'danger' : ($state < 10 ? 'warning' : 'success')),

                TextColumn::make('utilization_percentage')
                    ->label('Utilization')
                    ->suffix('%')
                    ->numeric(2)
                    ->sortable()
                    ->color(fn (float $state): string => match (true) {
                        $state >= 90 => 'danger',
                        $state >= 75 => 'warning',
                        default => 'success',
                    })
                    ->icon(fn (float $state): string => match (true) {
                        $state >= 90 => 'heroicon-o-exclamation-triangle',
                        $state >= 75 => 'heroicon-o-arrow-trending-up',
                        default => 'heroicon-o-check-circle',
                    }),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'active' => 'Active',
                        'inactive' => 'Inactive',
                        'maintenance' => 'Maintenance',
                        'full' => 'Full',
                    ]),
                Tables\Filters\SelectFilter::make('box_type')
                    ->label('Box Type')
                    ->options([
                        'fiber' => 'Fiber',
                        'copper' => 'Copper',
                        'hybrid' => 'Hybrid',
                    ]),
                Tables\Filters\SelectFilter::make('branch_id')
                    ->label('Branch')
                    ->relationship('branch', 'name'),
                Tables\Filters\SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->relationship('tenant', 'name'),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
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
            'index' => Pages\ListDistributionBoxes::route('/'),
            'create' => Pages\CreateDistributionBox::route('/create'),
            'edit' => Pages\EditDistributionBox::route('/{record}/edit'),
            'view' => Pages\ViewDistributionBox::route('/{record}'),
        ];
    }
}
