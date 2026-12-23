<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\BeftnBatchResource\Pages;
use App\Models\BeftnBatch;
use App\Services\Payment\DirectDebitClearingService;
use App\Services\Rbac\RbacService;
use Filament\Forms\Components\DatePicker;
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
use Illuminate\Support\Str;

/**
 * Part 5 P0 #9: BEFTN / NPSB / RTGS Direct Debit Clearing Batch Resource.
 *
 * Reuses existing `beftn_batches` / `beftn_transactions` tables and
 * `DirectDebitClearingService`. Note: live bank SFTP/API submission transport
 * remains an external integration dependency.
 */
class BeftnBatchResource extends Resource
{
    protected static ?string $model = BeftnBatch::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-library';

    protected static ?string $navigationGroup = 'Financial Accounting';

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'batch_number';

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', BeftnBatch::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', BeftnBatch::class);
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
        return Gate::allows('deleteAny', BeftnBatch::class);
    }

    /**
     * @return Builder<BeftnBatch>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<BeftnBatch> $query */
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
                Section::make('Clearing Batch Details')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('batch_number')
                                ->label('Batch Number')
                                ->required()
                                ->maxLength(64)
                                ->default(fn (): string => 'DD-BEFTN-'.now()->format('Ymd').'-'.strtoupper(Str::random(6))),

                            Select::make('clearing_type')
                                ->label('Clearing Rail')
                                ->required()
                                ->default('BEFTN')
                                ->options([
                                    'BEFTN' => 'BEFTN',
                                    'NPSB' => 'NPSB',
                                    'RTGS' => 'RTGS',
                                ]),

                            DatePicker::make('settlement_date')
                                ->label('Settlement Date')
                                ->required()
                                ->default(now()->addWeekday()),

                            Select::make('status')
                                ->label('Status')
                                ->required()
                                ->default('pending')
                                ->options([
                                    'pending' => 'Pending',
                                    'submitted' => 'Submitted',
                                    'partially_settled' => 'Partially Settled',
                                    'settled' => 'Settled',
                                    'failed' => 'Failed',
                                ]),

                            TextInput::make('originator_name')
                                ->label('Originator Name')
                                ->maxLength(128)
                                ->nullable(),

                            TextInput::make('originator_bank_code')
                                ->label('Bank Code')
                                ->maxLength(16)
                                ->nullable(),

                            TextInput::make('originator_routing_no')
                                ->label('Routing Number')
                                ->maxLength(16)
                                ->nullable(),

                            TextInput::make('originator_account_no')
                                ->label('Account Number')
                                ->maxLength(64)
                                ->nullable(),

                            TextInput::make('file_reference')
                                ->label('ISO 20022 File Reference')
                                ->maxLength(128)
                                ->nullable(),
                        ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('batch_number')
                    ->label('Batch #')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('clearing_type')
                    ->label('Rail')
                    ->badge()
                    ->sortable(),

                TextColumn::make('settlement_date')
                    ->label('Settlement')
                    ->date('Y-m-d')
                    ->sortable(),

                TextColumn::make('total_count')
                    ->label('Tx Count')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('total_amount_bdt')
                    ->label('Amount (BDT)')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'settled' => 'success',
                        'submitted', 'partially_settled' => 'info',
                        'failed' => 'danger',
                        default => 'warning',
                    })
                    ->sortable(),

                TextColumn::make('file_reference')
                    ->label('File Ref')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('submitted_at')
                    ->label('Submitted')
                    ->dateTime('M j, Y H:i')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('clearing_type')
                    ->label('Clearing Rail')
                    ->options([
                        'BEFTN' => 'BEFTN',
                        'NPSB' => 'NPSB',
                        'RTGS' => 'RTGS',
                    ]),

                SelectFilter::make('status')
                    ->options([
                        'pending' => 'Pending',
                        'submitted' => 'Submitted',
                        'partially_settled' => 'Partially Settled',
                        'settled' => 'Settled',
                        'failed' => 'Failed',
                    ]),
            ])
            ->actions([
                Action::make('mark_submitted')
                    ->label('Submit Batch')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('info')
                    ->requiresConfirmation()
                    ->visible(fn (BeftnBatch $record): bool => $record->status === 'pending' && Gate::allows('update', $record))
                    ->action(function (BeftnBatch $record): void {
                        app(DirectDebitClearingService::class)->submitBatch((string) $record->id);
                        Notification::make()
                            ->title("Batch {$record->batch_number} marked submitted")
                            ->body('Note: Live bank SFTP/API transmission requires external bank integration.')
                            ->success()
                            ->send();
                    }),

                EditAction::make(),
            ])
            ->defaultSort('settlement_date', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBeftnBatches::route('/'),
            'create' => Pages\CreateBeftnBatch::route('/create'),
            'edit' => Pages\EditBeftnBatch::route('/{record}/edit'),
        ];
    }
}
