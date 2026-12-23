<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\FieldTechnicianResource\Pages;
use App\Models\FieldTechnician;
use App\Services\Rbac\RbacService;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Part 5 P0 #8: Field Technician Directory & Availability Management Resource.
 *
 * Backed directly by existing `field_technicians` table (`zone`, `status`,
 * `current_lat`/`current_lng`) and `workOrders()` relation.
 */
class FieldTechnicianResource extends Resource
{
    protected static ?string $model = FieldTechnician::class;

    protected static ?string $navigationIcon = 'heroicon-o-identification';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'name';

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', FieldTechnician::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', FieldTechnician::class);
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
        return Gate::allows('deleteAny', FieldTechnician::class);
    }

    /**
     * @return Builder<FieldTechnician>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<FieldTechnician> $query */
        $query = parent::getEloquentQuery();
        $user = auth()->user();

        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }

        if (app(RbacService::class)->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return $query;
        }

        if ($user->tenant_id === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('tenant_id', (int) $user->tenant_id);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Technician Profile')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('name')
                                ->label('Full Name')
                                ->required()
                                ->maxLength(128),

                            TextInput::make('phone')
                                ->label('Phone Number')
                                ->tel()
                                ->required()
                                ->maxLength(32),

                            TextInput::make('email')
                                ->label('Email Address')
                                ->email()
                                ->maxLength(160)
                                ->nullable(),

                            TextInput::make('zone')
                                ->label('Service Zone')
                                ->maxLength(64)
                                ->placeholder('e.g., Dhaka-North')
                                ->nullable(),

                            Select::make('status')
                                ->label('Availability Status')
                                ->required()
                                ->default('available')
                                ->options([
                                    'available' => 'Available',
                                    'on_job' => 'On Job',
                                    'off_duty' => 'Off Duty',
                                ]),
                        ]),

                        Grid::make(2)->schema([
                            TextInput::make('current_lat')
                                ->label('Last Known Latitude')
                                ->numeric()
                                ->nullable(),

                            TextInput::make('current_lng')
                                ->label('Last Known Longitude')
                                ->numeric()
                                ->nullable(),
                        ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Technician')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('phone')
                    ->label('Phone')
                    ->searchable(),

                TextColumn::make('email')
                    ->label('Email')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('zone')
                    ->label('Zone')
                    ->placeholder('Unassigned')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'available' => 'success',
                        'on_job' => 'warning',
                        default => 'gray',
                    })
                    ->sortable(),

                TextColumn::make('active_work_orders_count')
                    ->label('Active Jobs')
                    ->counts([
                        'workOrders as active_work_orders_count' => fn (Builder $query): Builder => $query->whereIn('status', ['assigned', 'in_progress']),
                    ])
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Registered')
                    ->dateTime('M j, Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'available' => 'Available',
                        'on_job' => 'On Job',
                        'off_duty' => 'Off Duty',
                    ]),

                SelectFilter::make('zone')
                    ->label('Zone')
                    ->options(fn (): array => self::tenantZoneOptions()),
            ])
            ->actions([
                Action::make('set_available')
                    ->label('Set Available')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (FieldTechnician $record): bool => $record->status !== 'available' && Gate::allows('update', $record))
                    ->action(function (FieldTechnician $record): void {
                        $activeJobs = $record->workOrders()
                            ->whereIn('status', ['assigned', 'in_progress'])
                            ->count();

                        if ($activeJobs > 0) {
                            Notification::make()
                                ->title('Technician has active work orders')
                                ->body("Complete or reassign {$activeJobs} active job(s) before marking available.")
                                ->warning()
                                ->send();

                            return;
                        }

                        $record->update(['status' => 'available']);
                        Notification::make()->title("{$record->name} marked available")->success()->send();
                    }),

                Action::make('set_off_duty')
                    ->label('Off Duty')
                    ->icon('heroicon-o-moon')
                    ->color('gray')
                    ->visible(fn (FieldTechnician $record): bool => $record->status === 'available' && Gate::allows('update', $record))
                    ->action(function (FieldTechnician $record): void {
                        $record->update(['status' => 'off_duty']);
                        Notification::make()->title("{$record->name} marked off duty")->info()->send();
                    }),

                EditAction::make(),
            ])
            ->defaultSort('name');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFieldTechnicians::route('/'),
            'create' => Pages\CreateFieldTechnician::route('/create'),
            'edit' => Pages\EditFieldTechnician::route('/{record}/edit'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function tenantZoneOptions(): array
    {
        $query = self::getEloquentQuery()
            ->whereNotNull('zone')
            ->distinct()
            ->orderBy('zone');

        /** @var array<string, string> $zones */
        $zones = $query->pluck('zone', 'zone')->all();

        return $zones;
    }
}
