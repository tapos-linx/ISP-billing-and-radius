<?php

declare(strict_types=1);
use Illuminate\Database\Eloquent\Model;

namespace App\Filament\Resources;

use App\Filament\Resources\AgentCommissionResource\Pages;
use App\Filament\Resources\AgentCommissionResource\Widgets;
use App\Models\AgentCommission;
use App\Models\Agent;
use App\Models\Invoice;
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

class AgentCommissionResource extends Resource
{
    protected static ?string $model = AgentCommission::class;

    protected static ?string $navigationIcon = 'heroicon-o-percent';
    protected static ?string $navigationGroup = 'Human Resources';
    protected static ?int $navigationSort = 12;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', AgentCommission::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', AgentCommission::class);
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
        return Gate::allows('deleteAny', AgentCommission::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Select::make('agent_id')
                    ->label('Agent')
                    ->relationship('agent', 'name')
                    ->searchable()
                    ->preload()
                    ->required(),

                Select::make('invoice_id')
                    ->label('Invoice')
                    ->relationship('invoice', 'invoice_id')
                    ->searchable()
                    ->placeholder('Optional - select invoice if commission is invoice-based'),

                TextInput::make('commission_amount_bdt')
                    ->label('Commission Amount (BDT)')
                    ->numeric()
                    ->prefix('৳')
                    ->required()
                    ->step('0.01'),

                TextInput::make('net_payable_bdt')
                    ->label('Net Payable (BDT)')
                    ->numeric()
                    ->prefix('৳')
                    ->readonly()
                    ->step('0.01'),

                Select::make('commission_type')
                    ->label('Commission Type')
                    ->options([
                        'percentage' => 'Percentage-based',
                        'fixed' => 'Fixed Amount',
                    ])
                    ->default('percentage')
                    ->required(),

                TextInput::make('commission_rate_percent')
                    ->label('Commission Rate (%)')
                    ->numeric()
                    ->default(15.00)
                    ->step('0.01')
                    ->placeholder('e.g., 15.00 for 15%')
                    ->disabled(fn (string $state, ?form $form): bool => $state === 'fixed'),

                Select::make('status')
                    ->label('Status')
                    ->options([
                        'pending' => 'Pending',
                        'paid' => 'Paid',
                        'reversed' => 'Reversed',
                    ])
                    ->default('pending')
                    ->required(),

                Textarea::make('description')
                    ->label('Description')
                    ->maxLength(256)
                    ->rows(3)
                    ->placeholder('Optional - commission description'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('agent.name')
                    ->label('Agent Name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('invoice.invoice_id')
                    ->label('Invoice ID')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('commission_amount_bdt')
                    ->label('Commission Amount')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('net_payable_bdt')
                    ->label('Net Payable')
                    ->money('BDT')
                    ->sortable(),

                Select::make('commission_type')
                    ->label('Commission Type')
                    ->options([
                        'percentage' => 'Percentage-based',
                        'fixed' => 'Fixed Amount',
                    ])
                    ->sortable(),

                TextColumn::make('commission_rate_percent')
                    ->label('Rate (%)')
                    ->sortable(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'primary' => 'pending',
                        'success' => 'paid',
                        'danger' => 'reversed',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'pending' => '🟡 Pending',
                        'paid' => '✅ Paid',
                        'reversed' => '🟫 Reversed',
                        default => $state,
                    }),
            ])
            ->filters([
                SelectFilter::make('agent_id')
                    ->label('Agent')
                    ->relationship('agent', 'name'),
                SelectFilter::make('commission_type')
                    ->label('Commission Type')
                    ->options([
                        'percentage' => 'Percentage-based',
                        'fixed' => 'Fixed Amount',
                    ]),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'pending' => 'Pending',
                        'paid' => 'Paid',
                        'reversed' => 'Reversed',
                    ]),
            ])
            ->actions([
                Action::make('view')
                    ->icon('heroicon-o-eye')
                    ->color('primary')
                    ->action(function (AgentCommission $record): void {
                        Notification::make()
                            ->title('Commission Details')
                            ->body("Agent: {$record->agent->name}\nInvoice: ".(($record->invoice?->invoice_id) ?? 'N/A')."\nAmount: {$record->commission_amount_bdt} BDT\nStatus: {$record->status}")
                            ->info()
                            ->send();
                    }),

                Action::make('mark-as-paid')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->action(function (AgentCommission $record): void {
                        Notification::make()
                            ->title('Commission Marked Paid')
                            ->body("Commission of {$record->commission_amount_bdt} BDT for {$record->agent->name} marked as paid")
                            ->success()
                            ->send();
                    }),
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
            'index' => Pages\ListAgentCommissions::route('/'),
            'create' => Pages\CreateAgentCommission::route('/create'),
            'edit' => Pages\EditAgentCommission::route('/{record}/edit'),
        ];
    }
}