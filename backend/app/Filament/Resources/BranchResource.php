<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\BranchResource\Pages;
use App\Models\Branch;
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

class BranchResource extends Resource
{
    protected static ?string $model = Branch::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?string $navigationGroup = 'Geographic Hierarchy';

    protected static ?int $navigationSort = 3;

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
                Section::make('Branch Information')
                    ->schema([
                        Grid::make(2)->schema([
                            Select::make('subzone_id')
                                ->label('Parent Subzone')
                                ->relationship('subzone', 'name')
                                ->searchable()
                                ->preload()
                                ->required()
                                ->helperText('Select the parent subzone'),

                            TextInput::make('code')
                                ->label('Branch Code')
                                ->required()
                                ->maxLength(32)
                                ->unique(ignoreRecord: true)
                                ->placeholder('e.g., BR_MIRPUR_DHANMONDI'),

                            TextInput::make('name')
                                ->label('Branch Name')
                                ->required()
                                ->maxLength(128)
                                ->unique(ignoreRecord: true)
                                ->placeholder('e.g., Mirpur Dhanmondi Branch'),

                            Select::make('status')
                                ->label('Status')
                                ->options([
                                    'active' => 'Active',
                                    'inactive' => 'Inactive',
                                    'maintenance' => 'Maintenance',
                                ])
                                ->default('active')
                                ->required(),

                            TextInput::make('phone')
                                ->label('Phone')
                                ->tel()
                                ->maxLength(32)
                                ->placeholder('+8801700000000'),

                            TextInput::make('email')
                                ->label('Email')
                                ->email()
                                ->maxLength(128)
                                ->placeholder('branch@example.com'),

                            TextInput::make('manager_name')
                                ->label('Manager Name')
                                ->maxLength(128)
                                ->placeholder('Branch Manager Name'),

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
                            ->placeholder('Physical address of the branch'),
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

                TextColumn::make('available_ports')
                    ->label('Available Ports')
                    ->numeric()
                    ->sortable()
                    ->color(fn (int $state): string => $state <= 0 ? 'danger' : ($state < 10 ? 'warning' : 'success'))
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
                Tables\Filters\SelectFilter::make('subzone_id')
                    ->label('Subzone')
                    ->relationship('subzone', 'name'),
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
            'index' => Pages\ListBranches::route('/'),
            'create' => Pages\CreateBranch::route('/create'),
            'edit' => Pages\EditBranch::route('/{record}/edit'),
            'view' => Pages\ViewBranch::route('/{record}'),
        ];
    }
}
