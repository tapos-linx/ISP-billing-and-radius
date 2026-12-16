<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\BankStatementLineResource\Pages;
use App\Models\BankStatementLine;
use App\Services\Billing\BankReconciliationService;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class BankStatementLineResource extends Resource
{
    protected static ?string $model = BankStatementLine::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationGroup = 'Financial Accounting';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', BankStatementLine::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', BankStatementLine::class);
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
        return Gate::allows('deleteAny', BankStatementLine::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Select::make('statement_id')
                    ->label('Bank Statement')
                    ->relationship('statement', 'statement_id')
                    ->searchable()
                    ->prepend('Select Statement')
                    ->required(),

                TextInput::make('reference_number')
                    ->label('Reference Number')
                    ->maxLength(191),

                TextInput::make('description')
                    ->label('Description')
                    ->maxLength(255),

                TextInput::make('amount_bdt')
                    ->Label('Amount (BDT)')
                    ->numeric()
                    ->step(0.01)
                    ->required(),

                Select::make('match_status')
                    ->Label('Match Status')
                    ->required()
                    ->options([
                        'pending' => 'Pending',
                        'reconciled' => 'Reconciled',
                        'unmatched' => 'Unmatched',
                        'partial' => 'Partial Match',
                    ])
                    ->default('pending'),

                Select::make('invoice_id')
                    ->Label('Matched Invoice')
                    ->relationship('matchedInvoice', 'invoice_id')
                    ->searchable()
                    ->prepend('Select Invoice')
                    ->nullable(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('line_id')
                    ->Label('Line ID')
                    ->searchable()
                    ->sortable()
                    ->limit(20),

                TextColumn::make('statement.statement_id')
                    ->Label('Statement ID')
                    ->sortable(),

                TextColumn::make('tenant.name')
                    ->Label('Tenant')
                    ->sortable(),

                TextColumn::make('reference_number')
                    ->Label('Reference Number')
                    ->sortable(),

                TextColumn::make('description')
                    ->Label('Description')
                    ->sortable(),

                TextColumn::make('amount_bdt')
                    ->Label('Amount (BDT)')
                    ->money('BDT')
                    ->sortable(),

                BadgeColumn::make('match_status')
                    ->Label('Match Status')
                    ->colors([
                        'primary' => 'pending',
                        'success' => 'reconciled',
                        'warning' => 'partial',
                        'danger' => 'unmatched',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'pending' => 'Pending',
                        'reconciled' => 'Reconciled',
                        'partial' => 'Partial Match',
                        'unmatched' => 'Unmatched',
                        default => ucfirst($state),
                    }),

                TextColumn::make('matchedInvoice.invoice_id')
                    ->Label('Matched Invoice')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('transaction_date')
                    ->Label('Transaction Date')
                    ->date('M d, Y')
                    ->sortable(),

                TextColumn::make('created_at')
                    ->Label('Created')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('match_status')
                    ->Label('Match Status')
                    ->options([
                        'pending' => 'Pending',
                        'reconciled' => 'Reconciled',
                        'partial' => 'Partial Match',
                        'unmatched' => 'Unmatched',
                    ]),
                SelectFilter::make('statement_id')
                    ->Label('Statement ID')
                    ->relationship('statement', 'statement_id'),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
                Tables\Actions\Action::make('approve_partial')
                    ->label('Approve Partial Match')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (BankStatementLine $record): bool => $record->match_status === 'partial')
                    ->form([
                        TextInput::make('partial_amount_bdt')
                            ->label('Partial Amount (BDT)')
                            ->numeric()
                            ->step(0.01)
                            ->required()
                            ->default(function (BankStatementLine $record): float {
                                return (float) $record->amount_bdt;
                            }),
                    ])
                    ->action(function (array $data, BankStatementLine $record): void {
                        $service = app(BankReconciliationService::class);
                        $result = $service->reconcileLinePartial(
                            $record->line_id,
                            $record->matched_invoice_id ?? '',
                            (float) ($data['partial_amount_bdt'] ?? $record->amount_bdt)
                        );

                        if ($result['reconciled'] ?? false) {
                            Notification::make()
                                ->title('Partial Match Approved')
                                ->body("Line {$record->line_id} reconciled partially against invoice {$result['invoice_id']}.")
                                ->success()
                                ->send();
                        } else {
                            Notification::make()
                                ->title('Partial Match Approval Failed')
                                ->body('Unable to approve the partial match.')
                                ->danger()
                                ->send();
                        }
                    }),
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
            'index' => Pages\ListBankStatementLines::route('/'),
            'create' => Pages\CreateBankStatementLine::route('/create'),
            'edit' => Pages\EditBankStatementLine::route('/{record}/edit'),
        ];
    }
}
