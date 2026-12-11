<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\CgnatLogResource\Pages;
use App\Models\CgnatBinding;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class CgnatLogResource extends Resource
{
    protected static ?string $model = CgnatBinding::class;

    protected static ?string $navigationIcon = 'heroicon-o-globe';

    protected static ?string $navigationGroup = 'Configuration';

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', CgnatBinding::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', CgnatBinding::class);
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
        return Gate::allows('deleteAny', CgnatBinding::class);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('tenant_id', auth()->user()?->tenant_id ?? null);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('CGNAT Binding Information')
                    ->schema([
                        TextInput::make('tenant_id')
                            ->label('Tenant ID')
                            ->numeric()
                            ->disabled(),

                        TextInput::make('subscriber_id')
                            ->label('Subscriber ID')
                            ->required()
                            ->maxLength(36)
                            ->placeholder('e.g., sub_abc123'),

                        TextInput::make('private_ip')
                            ->label('Private IP')
                            ->maxLength(45)
                            ->placeholder('e.g., 10.0.0.1'),

                        TextInput::make('public_ip')
                            ->label('Public IP')
                            ->maxLength(45)
                            ->placeholder('e.g., 203.0.113.1'),

                        TextInput::make('port_start')
                            ->label('Port Start')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(65535),

                        TextInput::make('port_end')
                            ->label('Port End')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(65535),

                        TextInput::make('allocated_at')
                            ->label('Allocated At')
                            ->dateTimePicker(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('tenant_id')
                    ->label('Tenant ID')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('subscriber.username')
                    ->label('Subscriber')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('private_ip')
                    ->label('Private IP')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('public_ip')
                    ->label('Public IP')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('port_start')
                    ->label('Port Start')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('port_end')
                    ->label('Port End')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('allocated_at')
                    ->label('Allocated At')
                    ->dateTime('M j, Y H:i')
                    ->sortable(),

                TextColumn::make('released_at')
                    ->label('Released At')
                    ->dateTime('M j, Y H:i')
                    ->sortable(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'active',
                        'danger' => 'released',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'allocated' => 'Active',
                        'released' => 'Released',
                        default => $state,
                    }),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('tenant_id')
                    ->label('Tenant ID')
                    ->numeric(),
                Tables\Filters\SelectFilter::make('public_ip'),
                Tables\Filters\SelectFilter::make('port_start'),
            ])
            ->actions([
                Action::make('details')
                    ->label('Details')
                    ->icon('heroicon-o-eye')
                    ->modalButton('Details')
                    ->modal([
                        'title' => 'CGNAT Binding Details',
                        'closable' => true,
                        'maxWidth' => 'lg',
                    ])
                    ->schema([
                        Form::make()
                            ->schema([
                                Section::make('Binding Details')
                                    ->schema([
                                        TextInput::make('tenant_id')
                                            ->label('Tenant ID')
                                            ->numeric()
                                            ->disabled(),

                                        TextInput::make('subscriber_id')
                                            ->label('Subscriber ID')
                                            ->required()
                                            ->maxLength(36),

                                        TextInput::make('private_ip')
                                            ->label('Private IP')
                                            ->maxLength(45),

                                        TextInput::make('public_ip')
                                            ->label('Public IP')
                                            ->maxLength(45),

                                        TextInput::make('port_start')
                                            ->label('Port Start')
                                            ->numeric(),

                                        TextInput::make('port_end')
                                            ->label('Port End')
                                            ->numeric(),

                                        TextInput::make('allocated_at')
                                            ->label('Allocated At')
                                            ->dateTimePicker(),

                                        TextInput::make('released_at')
                                            ->label('Released At')
                                            ->dateTimePicker(),
                                    ]),
                            ]),
                    ])
                    ->canView(fn (CgnatBinding $record): bool => Gate::allows('view', $record)),

                Action::make('release')
                    ->label('Release Binding')
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->action(function (CgnatBinding $record): void {
                        if ($record->released_at !== null) {
                            Notification::make()
                                ->title('Already Released')
                                ->body('This binding has already been released on '.$record->released_at?->toDateTimeString())
                                ->warning()
                                ->send();

                            return;
                        }

                        $record->released_at = now();

                        $record->save();

                        Notification::make()
                            ->title('Binding Released')
                            ->body("CGNAT binding for {$record->private_ip} -> {$record->public_ip} released.")
                            ->success()
                            ->send();
                    })
                    ->requiresConfirmation(),

                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('allocated_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCgnatLogs::route('/'),
            'create' => Pages\CreateCgnatLog::route('/create'),
            'edit' => Pages\EditCgnatLog::route('/{record}/edit'),
            'view' => Pages\ViewCgnatLog::route('/{record}'),
        ];
    }
}
