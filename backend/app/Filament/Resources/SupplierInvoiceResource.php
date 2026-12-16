<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\SupplierInvoiceResource\Pages;
use App\Models\SupplierInvoice;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Forms\Sections\Section;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\BulkActionGroup;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Filament\Resources\Resource;

class SupplierInvoiceResource extends Resource
{
    protected static ?string $model = SupplierInvoice::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationGroup = 'Financial Accounting';

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', SupplierInvoice::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', SupplierInvoice::class);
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
        return Gate::allows('deleteAny', SupplierInvoice::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Supplier Invoice Details')
                    ->schema([
                        Select::make('vendor_id')
                            ->label('Vendor')
                            ->relationship('vendor', 'vendor_name')
                            ->required()
                            ->searchable(),

                        Select::make('expense_category_id')
                            ->label('Expense Category')
                            ->relationship('expenseCategory', 'name')
                            ->searchable()
                            ->nullable(),

                        TextInput::make('invoice_id')
                            ->label('Invoice ID')
                            ->maxLength(32)
                            ->unique(ignoreRecord: true)
                            ->required()
                            ->placeholder('e.g., SI-20261216-001'),

                        TextInput::make('reference_number')
                            ->label('Reference Number')
                            ->maxLength(64)
                            ->placeholder('Optional reference number'),

                        TextInput::make('subtotal_bdt')
                            ->label('Subtotal (BDT)')
                            ->numeric()
                            ->decimal(2)
                            ->default(0.00)
                            ->required(),

                        TextInput::make('discount_amount_bdt')
                            ->label('Discount Amount (BDT)')
                            ->numeric()
                            ->decimal(2)
                            ->default(0.00)
                            ->required(),

                        TextInput::make('vat_amount_bdt')
                            ->label('VAT Amount (BDT)')
                            ->numeric()
                            ->decimal(2)
                            ->default(0.00)
                            ->required(),

                        TextInput::make('total_bdt')
                            ->label('Total (BDT)')
                            ->numeric()
                            ->decimal(2)
                            ->required(),

                        TextInput::make('description')
                            ->label('Description')
                            ->maxLength(255)
                            ->placeholder('Optional description'),

                        Select::make('payment_method')
                            ->label('Payment Method')
                            ->options([
                                'cash' => 'Cash',
                                'bkash' => 'bKash',
                                'nagad' => 'Nagad',
                                'bank_transfer' => 'Bank Transfer',
                                'card' => 'Card',
                            ])
                            ->required()
                            ->default('cash'),

                        Select::make('invoice_date')
                            ->label('Invoice Date')
                            ->date()
                            ->required()
                            ->default(now()),

                        Select::make('due_date')
                            ->label('Due Date')
                            ->date()
                            ->required(),

                        Select::make('paid_date')
                            ->label('Paid Date')
                            ->date()
                            ->nullable(),

                        Select::make('status')
                            ->label('Status')
                            ->options([
                                'draft' => 'Draft',
                                'sent' => 'Sent',
                                'paid' => 'Paid',
                                'partial' => 'Partially Paid',
                                'overdue' => 'Overdue',
                                'cancelled' => 'Cancelled',
                            ])
                            ->required()
                            ->default('draft'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('vendor.vendor_name')
                    ->label('Vendor')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('expenseCategory.name')
                    ->label('Category')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('invoice_id')
                    ->label('Invoice ID')
                    ->searchable()
                    ->sortable()
                    ->limit(10),

                TextColumn::make('reference_number')
                    ->label('Reference Number')
                    ->searchable()
                    ->limit(10),

                TextColumn::make('subtotal_bdt')
                    ->label('Subtotal (BDT)')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('discount_amount_bdt')
                    ->label('Discount (BDT)')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('vat_amount_bdt')
                    ->label('VAT (BDT)')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('total_bdt')
                    ->label('Total (BDT)')
                    ->money('BDT')
                    ->sortable(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'primary' => 'draft',
                        'success' => 'paid',
                        'warning' => 'partial',
                        'info' => 'sent',
                        'danger' => 'overdue',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'draft' => 'Draft',
                        'sent' => 'Sent',
                        'paid' => 'Paid',
                        'partial' => 'Partially Paid',
                        'overdue' => 'Overdue',
                        'cancelled' => 'Cancelled',
                        default => ucfirst($state),
                    }),

                TextColumn::make('invoice_date')
                    ->label('Invoice Date')
                    ->date()
                    ->sortable(),

                TextColumn::make('due_date')
                    ->label('Due Date')
                    ->date()
                    ->sortable(),

                TextColumn::make('paid_date')
                    ->label('Paid Date')
                    ->date()
                    ->sortable(),

                BadgeColumn::make('payment_method')
                    ->label('Payment Method')
                    ->colors([
                        'primary' => 'cash',
                        'success' => 'bkash',
                        'warning' => 'nagad',
                        'info' => 'bank_transfer',
                        'danger' => 'card',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'cash' => 'Cash',
                        'bkash' => 'bKash',
                        'nagad' => 'Nagad',
                        'bank_transfer' => 'Bank Transfer',
                        'card' => 'Card',
                        default => ucfirst($state),
                    }),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('updated_at')
                    ->label('Updated')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('vendor_id')
                    ->label('Vendor')
                    ->relationship('vendor', 'vendor_name')
                    ->searchable(),

                SelectFilter::make('expense_category_id')
                    ->label('Expense Category')
                    ->relationship('expenseCategory', 'name')
                    ->searchable(),

                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'draft' => 'Draft',
                        'sent' => 'Sent',
                        'paid' => 'Paid',
                        'partial' => 'Partially Paid',
                        'overdue' => 'Overdue',
                        'cancelled' => 'Cancelled',
                    ]),
            ])
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon('heroicon-o-eye'),

                EditAction::make(),
                DeleteAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteAction::make(),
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
            'index' => Pages\ListSupplierInvoices::route('/'),
            'create' => Pages\CreateSupplierInvoice::route('/create'),
            'edit' => Pages\EditSupplierInvoice::route('/{record}/edit'),
            'view' => Pages\ViewSupplierInvoice::route('/{record}'),
        ];
    }
}
