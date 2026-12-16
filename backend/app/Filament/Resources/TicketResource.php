<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\TicketResource\Pages;
use App\Models\Ticket;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class TicketResource extends Resource
{
    protected static ?string $model = Ticket::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', Ticket::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', Ticket::class);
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
        return Gate::allows('deleteAny', Ticket::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Ticket Details')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('ticket_number')
                                ->label('Ticket Number')
                                ->required()
                                ->maxLength(64)
                                ->placeholder('e.g., T-001234'),

                            Select::make('category')
                                ->label('Category')
                                ->required()
                                ->options([
                                    'general' => 'General',
                                    'billing' => 'Billing',
                                    'technical' => 'Technical',
                                    'service' => 'Service',
                                    'account' => 'Account',
                                ]),

                            Select::make('priority')
                                ->label('Priority')
                                ->required()
                                ->options([
                                    'low' => 'Low',
                                    'medium' => 'Medium',
                                    'high' => 'High',
                                    'critical' => 'Critical',
                                ])
                                ->default('medium'),

                            Select::make('status')
                                ->label('Status')
                                ->required()
                                ->default('open')
                                ->options([
                                    'open' => 'Open',
                                    'in_progress' => 'In Progress',
                                    'pending' => 'Pending',
                                    'resolved' => 'Resolved',
                                    'closed' => 'Closed',
                                ]),

                            TextInput::make('subject')
                                ->label('Subject')
                                ->required()
                                ->maxLength(255)
                                ->placeholder('Brief description of the issue'),

                            Select::make('assigned_to_user_id')
                                ->label('Assigned To')
                                ->relationship('user', 'name')
                                ->searchable()
                                ->preload(),

                            DateTimePicker::make('sla_due_at')
                                ->label('SLA Due At')
                                ->native(false)
                                ->placeholder('SLA deadline'),

                            DateTimePicker::make('resolved_at')
                                ->label('Resolved At')
                                ->native(false)
                                ->placeholder('Resolution time'),
                        ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('ticket_number')
                    ->label('Ticket Number')
                    ->searchable()
                    ->sortable()
                    ->copyable(),

                TextColumn::make('subject')
                    ->label('Subject')
                    ->searchable()
                    ->sortable(),

                BadgeColumn::make('priority')
                    ->label('Priority')
                    ->colors([
                        'default' => 'low',
                        'warning' => 'medium',
                        'danger' => 'high',
                        'emerald' => 'critical',
                    ]),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'open',
                        'warning' => 'in_progress',
                        'info' => 'pending',
                        'primary' => 'resolved',
                        'danger' => 'closed',
                    ]),

                TextColumn::make('category')
                    ->label('Category')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('user.name')
                    ->label('Assigned To')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'open' => 'Open',
                        'in_progress' => 'In Progress',
                        'pending' => 'Pending',
                        'resolved' => 'Resolved',
                        'closed' => 'Closed',
                    ]),
                Tables\Filters\SelectFilter::make('priority')
                    ->options([
                        'low' => 'Low',
                        'medium' => 'Medium',
                        'high' => 'High',
                        'critical' => 'Critical',
                    ]),
                Tables\Filters\SelectFilter::make('category')
                    ->options([
                        'general' => 'General',
                        'billing' => 'Billing',
                        'technical' => 'Technical',
                        'service' => 'Service',
                        'account' => 'Account',
                    ]),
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
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTickets::route('/'),
            'create' => Pages\CreateTicket::route('/create'),
            'edit' => Pages\EditTicket::route('/{record}/edit'),
            'view' => Pages\ViewTicket::route('/{record}'),
        ];
    }
}
