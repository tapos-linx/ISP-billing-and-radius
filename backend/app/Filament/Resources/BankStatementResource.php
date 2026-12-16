<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\BankStatementResource\Pages;
use App\Models\BankStatement;
use App\Models\Tenant;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class BankStatementResource extends Resource
{
    protected static ?string $model = BankStatement::class;

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Financial Accounting';

    protected static ?int $navigationSort = 1;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', BankStatement::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', BankStatement::class);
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
        return Gate::allows('deleteAny', BankStatement::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Select::make('tenant_id')
                    ->label('Tenant')
                    ->options(
                        fn () => Tenant::pluck('name', 'id')
                            ->toArray()
                    )
                    ->searchable()
                    ->required(),

                TextInput::make('bank_name')
                    ->label('Bank Name')
                    ->required()
                    ->maxLength(191),

                TextInput::make('account_number')
                    ->label('Account Number')
                    ->required()
                    ->maxLength(64),

                DatePicker::make('statement_date')
                    ->label('Statement Date')
                    ->required()
                    ->displayFormat('Y-m-d'),

                TextInput::make('total_credits_bdt')
                    ->label('Total Credits (BDT)')
                    ->numeric()
                    ->step(0.01)
                    ->default(0.00)
                    ->disabled(),

                TextInput::make('total_debits_bdt')
                    ->label('Total Debits (BDT)')
                    ->numeric()
                    ->step(0.01)
                    ->default(0.00)
                    ->disabled(),

                Select::make('status')
                    ->label('Status')
                    ->required()
                    ->options(BankStatement::statuses())
                    ->default(BankStatement::STATUS_UPLOADED),

                Select::make('reconciliation_status')
                    ->label('Reconciliation Status')
                    ->options(BankStatement::statuses())
                    ->default(BankStatement::STATUS_UPLOADED),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('statement_id')
                    ->label('Statement ID')
                    ->searchable()
                    ->sortable()
                    ->limit(20),

                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('bank_name')
                    ->label('Bank Name')
                    ->sortable(),

                TextColumn::make('account_number')
                    ->label('Account Number')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('statement_date')
                    ->label('Statement Date')
                    ->date('M d, Y')
                    ->sortable(),

                TextColumn::make('total_credits_bdt')
                    ->label('Total Credits')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('total_debits_bdt')
                    ->label('Total Debits')
                    ->money('BDT')
                    ->sortable(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'primary' => BankStatement::STATUS_UPLOADED,
                        'warning' => BankStatement::STATUS_PARTIALLY_RECONCILED,
                        'success' => BankStatement::STATUS_FULLY_RECONCILED,
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        BankStatement::STATUS_UPLOADED => 'Uploaded',
                        BankStatement::STATUS_PARTIALLY_RECONCILED => 'Partially Reconciled',
                        BankStatement::STATUS_FULLY_RECONCILED => 'Fully Reconciled',
                        default => ucfirst($state),
                    }),

                BadgeColumn::make('reconciliation_status')
                    ->label('Reconciliation Status')
                    ->colors([
                        'primary' => BankStatement::STATUS_UPLOADED,
                        'warning' => BankStatement::STATUS_PARTIALLY_RECONCILED,
                        'success' => BankStatement::STATUS_FULLY_RECONCILED,
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        BankStatement::STATUS_UPLOADED => 'Uploaded',
                        BankStatement::STATUS_PARTIALLY_RECONCILED => 'Partially Reconciled',
                        BankStatement::STATUS_FULLY_RECONCILED => 'Fully Reconciled',
                        default => ucfirst($state),
                    }),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(BankStatement::statuses()),
                SelectFilter::make('reconciliation_status')
                    ->label('Reconciliation Status')
                    ->options(BankStatement::statuses()),
                SelectFilter::make('tenant_id')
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
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBankStatements::route('/'),
            'create' => Pages\CreateBankStatement::route('/create'),
            'edit' => Pages\EditBankStatement::route('/{record}/edit'),
        ];
    }
}
