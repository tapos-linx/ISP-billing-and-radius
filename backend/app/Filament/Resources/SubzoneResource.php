<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\SubzoneResource\Pages;
use App\Models\Subzone;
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

class SubzoneResource extends Resource
{
    protected static ?string $model = Subzone::class;

    protected static ?string $navigationIcon = 'heroicon-o-map';

    protected static ?string $navigationGroup = 'Geographic Hierarchy';

    protected static ?int $navigationSort = 2;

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
                Section::make('Subzone Information')
                    ->schema([
                        Grid::make(2)->schema([
                            Select::make('zone_id')
                                ->label('Parent Zone')
                                ->relationship('zone', 'name')
                                ->searchable()
                                ->preload()
                                ->required()
                                ->helperText('Select the parent zone'),

                            TextInput::make('code')
                                ->label('Subzone Code')
                                ->required()
                                ->maxLength(32)
                                ->unique(ignoreRecord: true)
                                ->placeholder('e.g., MIRPUR_10'),

                            TextInput::make('name')
                                ->label('Subzone Name')
                                ->required()
                                ->maxLength(128)
                                ->unique(ignoreRecord: true)
                                ->placeholder('e.g., Mirpur-10'),

                            Select::make('status')
                                ->label('Status')
                                ->options([
                                    'active' => 'Active',
                                    'inactive' => 'Inactive',
                                    'maintenance' => 'Maintenance',
                                ])
                                ->default('active')
                                ->required(),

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

                        Textarea::make('description')
                            ->label('Description')
                            ->rows(3)
                            ->columnSpanFull()
                            ->placeholder('Optional description of the subzone'),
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

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'active',
                        'warning' => 'maintenance',
                        'danger' => 'inactive',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'active' => '🟢 Active',
                        'inactive' => '🔴 Inactive',
                        'maintenance' => '🟡 Maintenance',
                        default => $state,
                    }),

                TextColumn::make('active_branches_count')
                    ->label('Branches')
                    ->numeric()
                    ->sortable()
                    ->badge()
                    ->color('warning'),

                TextColumn::make('active_boxes_count')
                    ->label('Dist. Boxes')
                    ->numeric()
                    ->sortable()
                    ->badge()
                    ->color('primary'),

                TextColumn::make('total_ports')
                    ->label('Total Ports')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('used_ports')
                    ->label('Used Ports')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('utilization_percentage')
                    ->label('Utilization')
                    ->suffix('%')
                    ->numeric(2)
                    ->sortable()
                    ->color(fn (float $state): string => match (true) {
                        $state >= 90 => 'danger',
                        $state >= 75 => 'warning',
                        default => 'success',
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
                    ]),
                Tables\Filters\SelectFilter::make('zone_id')
                    ->label('Zone')
                    ->relationship('zone', 'name'),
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
            'index' => Pages\ListSubzones::route('/'),
            'create' => Pages\CreateSubzone::route('/create'),
            'edit' => Pages\EditSubzone::route('/{record}/edit'),
            'view' => Pages\ViewSubzone::route('/{record}'),
        ];
    }
}
