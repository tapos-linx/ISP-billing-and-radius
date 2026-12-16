<?php

declare(strict_types=1);
use Illuminate\Database\Eloquent\Model;

namespace App\Filament\Resources;

use App\Filament\Resources\AgentResource\Pages;
use App\Filament\Resources\AgentResource\Widgets;
use App\Models\Agent;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Tables\Actions\Action;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Filament\Resources\Resource;

class AgentResource extends Resource
{
    protected static ?string $model = Agent::class;

    protected static ?string $navigationIcon = 'heroicon-o-user-group';
    protected static ?string $navigationGroup = 'Human Resources';
    protected static ?int $navigationSort = 11;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', Agent::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', Agent::class);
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
        return Gate::allows('deleteAny', Agent::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                TextInput::make('name')
                    ->label('Name')
                    ->required()
                    ->maxLength(191),

                TextInput::make('code')
                    ->label('Agent Code')
                    ->required()
                    ->maxLength(32)
                    ->unique(ignoreRecord: true),

                Select::make('employee_id')
                    ->label('Related Employee')
                    ->relationship('employee', 'user.name')
                    ->searchable()
                    ->preload()
                    ->nullable(),

                TextInput::make('commission_rate_percent')
                    ->label('Commission Rate (%)')
                    ->numeric()
                    ->default(15.00)
                    ->step('0.01')
                    ->placeholder('e.g., 15.00 for 15%'),

                Select::make('status')
                    ->label('Status')
                    ->options([
                        'active' => 'Active',
                        'inactive' => 'Inactive',
                        'suspended' => 'Suspended',
                    ])
                    ->default('active')
                    ->required(),

                TextInput::make('contact_info')
                    ->label('Contact Info')
                    ->maxLength(256)
                    ->placeholder('Phone/Email'),

                TextInput::make('address')
                    ->label('Address')
                    ->maxLength(256)
                    ->placeholder('Agent address'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('code')
                    ->label('Agent Code')
                    ->sortable()
                    ->copyable(),

                TextColumn::make('employee.user.name')
                    ->label('Related Employee')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('commission_rate_percent')
                    ->label('Commission Rate (%)')
                    ->sortable(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'active',
                        'warning' => 'inactive',
                        'danger' => 'suspended',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'active' => '🟢 Active',
                        'inactive' => '🔴 Inactive',
                        'suspended' => '🟠 Suspended',
                        default => $state,
                    }),
            ])
            ->filters([
                SelectFilter::make('employee_id')
                    ->label('Related Employee')
                    ->relationship('employee', 'user.name'),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'active' => 'Active',
                        'inactive' => 'Inactive',
                        'suspended' => 'Suspended',
                    ]),
            ])
            ->actions([
                Action::make('view')
                    ->icon('heroicon-o-eye')
                    ->color('primary')
                    ->action(function (Agent $record): void {
                        Notification::make()
                            ->title('Agent Details')
                            ->body("Name: {$record->name}\nCode: {$record->code}\nEmployee: ".(($record->employee?->user->name) ?? 'None')."\nCommission: {$record->commission_rate_percent}%")
                            ->info()
                            ->send();
                    }),

                Action::make('edit')
                    ->icon('heroicon-o-pencil')
                    ->color('primary')
                    ->authorize(fn (Agent $record): bool => Gate::allows('update', $record)),

                Action::make('delete')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->authorize(fn (Agent $record): bool => Gate::allows('delete', $record)),
            ])
            ->bulkActions([
                \Filament\Tables\Actions\BulkActionGroup::make([
                    \Filament\Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAgents::route('/'),
            'create' => Pages\CreateAgent::route('/create'),
            'edit' => Pages\EditAgent::route('/{record}/edit'),
        ];
    }
}