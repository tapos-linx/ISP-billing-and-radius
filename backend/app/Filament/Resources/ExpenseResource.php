<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\ExpenseResource\Pages;
use App\Models\Expense;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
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

class ExpenseResource extends Resource
{
    protected static ?string $model = Expense::class;

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Financial Accounting';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', Expense::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', Expense::class);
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
        return Gate::allows('deleteAny', Expense::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Expense Details')
                    ->schema([
                        Select::make('expense_category_id')
                            ->label('Expense Category')
                            ->relationship('expenseCategory', 'name')
                            ->required()
                            ->searchable(),

                        TextInput::make('reference_number')
                            ->label('Reference Number')
                            ->maxLength(64)
                            ->placeholder('e.g., vendor invoice ref, check number'),

                        TextInput::make('amount_bdt')
                            ->label('Amount (BDT)')
                            ->numeric()
                            ->decimal(2)
                            ->required()
                            ->placeholder('0.00'),

                        TextInput::make('vat_amount_bdt')
                            ->label('VAT Amount (BDT)')
                            ->numeric()
                            ->decimal(2)
                            ->default(0.00)
                            ->placeholder('0.00'),

                        TextInput::make('total_bdt')
                            ->label('Total (BDT)')
                            ->numeric()
                            ->decimal(2)
                            ->required()
                            ->placeholder('0.00'),

                        TextInput::make('description')
                            ->label('Description')
                            ->maxLength(255)
                            ->placeholder('Optional description'),

                        TextInput::make('paid_by')
                            ->label('Paid By')
                            ->maxLength(32)
                            ->placeholder('cash, bank, mfs'),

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

                        Select::make('expense_date')
                            ->label('Expense Date')
                            ->date()
                            ->required()
                            ->default(now()),

                        Select::make('payment_date')
                            ->label('Payment Date')
                            ->date()
                            ->nullable(),

                        Toggle::make('is_reimbursable')
                            ->label('Reimbursable')
                            ->default(false),

                        Toggle::make('is_tax_deductible')
                            ->label('Tax Deductible')
                            ->default(true),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('expenseCategory.name')
                    ->label('Category')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('reference_number')
                    ->label('Reference Number')
                    ->searchable()
                    ->limit(10),

                TextColumn::make('amount_bdt')
                    ->label('Amount (BDT)')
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

                TextColumn::make('paid_by')
                    ->label('Paid By')
                    ->limit(10),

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

                TextColumn::make('expense_date')
                    ->label('Expense Date')
                    ->date()
                    ->sortable(),

                TextColumn::make('payment_date')
                    ->label('Payment Date')
                    ->date()
                    ->sortable(),

                BadgeColumn::make('is_reimbursable')
                    ->label('Reimburse')
                    ->colors([
                        'success' => 'yes',
                        'danger' => 'no',
                    ])
                    ->formatStateUsing(fn (string $state): string => $state ? 'Yes' : 'No'),

                BadgeColumn::make('is_tax_deductible')
                    ->label('Tax Deductible')
                    ->colors([
                        'success' => 'yes',
                        'danger' => 'no',
                    ])
                    ->formatStateUsing(fn (string $state): string => $state ? 'Yes' : 'No'),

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
                SelectFilter::make('expense_category_id')
                    ->label('Expense Category')
                    ->relationship('expenseCategory', 'name')
                    ->searchable(),

                SelectFilter::make('payment_method')
                    ->label('Payment Method')
                    ->options([
                        'cash' => 'Cash',
                        'bkash' => 'bKash',
                        'nagad' => 'Nagad',
                        'bank_transfer' => 'Bank Transfer',
                        'card' => 'Card',
                    ]),

                SelectFilter::make('is_reimbursable')
                    ->label('Reimbursable')
                    ->options([
                        '1' => 'Yes',
                        '0' => 'No',
                    ]),

                SelectFilter::make('is_tax_deductible')
                    ->label('Tax Deductible')
                    ->options([
                        '1' => 'Yes',
                        '0' => 'No',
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
            'index' => Pages\ListExpenses::route('/'),
            'create' => Pages\CreateExpense::route('/create'),
            'edit' => Pages\EditExpense::route('/{record}/edit'),
            'view' => Pages\ViewExpense::route('/{record}'),
        ];
    }
}
