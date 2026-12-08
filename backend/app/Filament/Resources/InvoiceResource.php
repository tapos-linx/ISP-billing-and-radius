<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\InvoiceResource\Pages;
use App\Models\Invoice;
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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Filament\Tables\Table;

class InvoiceResource extends Resource
{
    protected static ?string $model = Invoice::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', Invoice::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', Invoice::class);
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
        return Gate::allows('deleteAny', Invoice::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Invoice Details')
                    ->schema([
                        Grid::make(2)->schema([
                            Select::make('subscriber_id')
                                ->label('Subscriber')
                                ->relationship('subscriber', 'username')
                                ->searchable()
                                ->preload()
                                ->required(),

                            TextInput::make('amount_bdt')
                                ->label('Amount (BDT)')
                                ->numeric()
                                ->step(0.01)
                                ->required(),

                            TextInput::make('vat_rate_percent')
                                ->label('VAT Rate %')
                                ->numeric()
                                ->step(0.01)
                                ->default(15.00),

                            Select::make('status')
                                ->label('Status')
                                ->required()
                                ->default('unpaid')
                                ->options([
                                    'unpaid' => 'Unpaid',
                                    'paid' => 'Paid',
                                    'partial' => 'Partially Paid',
                                    'voided' => 'Voided',
                                    'credited' => 'Credited',
                                ]),

                            DateTimePicker::make('due_date')
                                ->label('Due Date')
                                ->native(false)
                                ->required(),

                            DateTimePicker::make('paid_at')
                                ->label('Paid At')
                                ->native(false),

                            TextInput::make('mushak_6_3_number')
                                ->label('Mushak 6.3 Number')
                                ->maxLength(64),

                            TextInput::make('customer_bin_nid')
                                ->label('Customer BIN/NID')
                                ->maxLength(64),
                        ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('invoice_id')
                    ->label('Invoice ID')
                    ->searchable()
                    ->sortable()
                    ->copyable()
                    ->limit(20),

                TextColumn::make('subscriber.username')
                    ->label('Subscriber')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('amount_bdt')
                    ->label('Amount')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('vat_amount_bdt')
                    ->label('VAT')
                    ->money('BDT')
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('total_bdt')
                    ->label('Total')
                    ->money('BDT')
                    ->sortable()
                    ->weight('bold'),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'danger' => 'unpaid',
                        'success' => 'paid',
                        'warning' => 'partial',
                        'gray' => 'voided',
                        'info' => 'credited',
                    ]),

                TextColumn::make('due_date')
                    ->label('Due Date')
                    ->dateTime('M j, Y')
                    ->sortable(),

                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'unpaid' => 'Unpaid',
                        'paid' => 'Paid',
                        'partial' => 'Partially Paid',
                        'voided' => 'Voided',
                        'credited' => 'Credited',
                    ]),
                Tables\Filters\SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->relationship('tenant', 'name'),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('due_date', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInvoices::route('/'),
            'create' => Pages\CreateInvoice::route('/create'),
            'edit' => Pages\EditInvoice::route('/{record}/edit'),
        ];
    }
}
