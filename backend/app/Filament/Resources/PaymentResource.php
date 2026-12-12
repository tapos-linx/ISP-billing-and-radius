<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\PaymentResource\Pages;
use App\Models\Payment;
use App\Models\Tenant;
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

class PaymentResource extends Resource
{
    protected static ?string $model = Payment::class;

    protected static ?string $navigationIcon = 'heroicon-o-credit-card';

    protected static ?string $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', Payment::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', Payment::class);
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
        return Gate::allows('deleteAny', Payment::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Payment Details')
                    ->schema([
                        Grid::make(2)->schema([
                            Select::make('subscriber_id')
                                ->label('Subscriber')
                                ->relationship('subscriber', 'username')
                                ->searchable()
                                ->preload()
                                ->required(),

                            TextInput::make('invoice_id')
                                ->label('Invoice ID')
                                ->required()
                                ->maxLength(128),

                            Select::make('tenant_id')
                                ->label('Tenant')
                                ->options(Tenant::all()->pluck('name', 'id'))
                                ->searchable()
                                ->preload()
                                ->required(),

                            TextInput::make('amount_bdt')
                                ->label('Amount (BDT)')
                                ->numeric()
                                ->step(0.01)
                                ->required(),

                            Select::make('gateway')
                                ->label('Gateway')
                                ->options([
                                    'sslcommerz' => 'SSLCommerz',
                                    'bkash' => 'bKash',
                                    'nagad' => 'Nagad',
                                    'cash' => 'Cash',
                                ])
                                ->required(),

                            TextInput::make('trx_id')
                                ->label('Transaction ID')
                                ->required()
                                ->maxLength(128)
                                ->unique(ignoreRecord: true),

                            Select::make('status')
                                ->label('Status')
                                ->required()
                                ->default('completed')
                                ->options([
                                    'completed' => 'Completed',
                                    'pending' => 'Pending',
                                    'failed' => 'Failed',
                                    'refunded' => 'Refunded',
                                ]),

                            DateTimePicker::make('paid_at')
                                ->label('Paid At')
                                ->native(false),
                        ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('trx_id')
                    ->label('Trx ID')
                    ->searchable()
                    ->sortable()
                    ->copyable(),

                TextColumn::make('subscriber.username')
                    ->label('Subscriber')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('invoice_id')
                    ->label('Invoice ID')
                    ->searchable()
                    ->sortable()
                    ->limit(20),

                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('amount_bdt')
                    ->label('Amount')
                    ->money('BDT')
                    ->sortable(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'completed',
                        'primary' => 'pending',
                        'danger' => 'failed',
                        'warning' => 'refunded',
                    ]),

                TextColumn::make('gateway')
                    ->label('Gateway')
                    ->sortable(),

                TextColumn::make('paid_at')
                    ->label('Paid At')
                    ->dateTime('M j, Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'completed' => 'Completed',
                        'pending' => 'Pending',
                        'failed' => 'Failed',
                        'refunded' => 'Refunded',
                    ]),
                Tables\Filters\SelectFilter::make('gateway')
                    ->options([
                        'sslcommerz' => 'SSLCommerz',
                        'bkash' => 'bKash',
                        'nagad' => 'Nagad',
                        'cash' => 'Cash',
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
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPayments::route('/'),
            'create' => Pages\CreatePayment::route('/create'),
            'edit' => Pages\EditPayment::route('/{record}/edit'),
        ];
    }
}
