<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\PurchaseOrderResource\Pages;
use App\Models\PurchaseOrder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Forms\Sections\Section;
use Filament\Resources\Resource;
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

class PurchaseOrderResource extends Resource
{
    protected static ?string $model = PurchaseOrder::class;

    protected static ?string $navigationIcon = 'heroicon-o-shopping-bag';

    protected static ?string $navigationGroup = 'Inventory & Procurement';

    protected static ?int $navigationSort = 1;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', PurchaseOrder::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', PurchaseOrder::class);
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
        return Gate::allows('deleteAny', PurchaseOrder::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Purchase Order Details')
                    ->schema([
                        Select::make('vendor_id')
                            ->label('Vendor')
                            ->relationship('vendor', 'vendor_name')
                            ->required()
                            ->searchable(),

                        TextInput::make('po_number')
                            ->label('PO Number')
                            ->maxLength(64)
                            ->unique(ignoreRecord: true)
                            ->required()
                            ->placeholder('e.g., PO-20261216-001'),

                        TextInput::make('reference_number')
                            ->label('Reference Number')
                            ->maxLength(64)
                            ->placeholder('Optional reference number'),

                        TextInput::make('subtotal_bdt')
                            ->Label('Subtotal (BDT)')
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

                        Select::make('status')
                            ->label('Status')
                            ->options([
                                'draft' => 'Draft',
                                'pending' => 'Pending',
                                'approved' => 'Approved',
                                'received' => 'Received',
                                'cancelled' => 'Cancelled',
                            ])
                            ->required()
                            ->default('draft'),

                        Select::make('order_date')
                            ->label('Order Date')
                            ->date()
                            ->required()
                            ->default(now()),

                        Select::make('expected_delivery_date')
                            ->label('Expected Delivery Date')
                            ->date()
                            ->required(),

                        Select::make('received_date')
                            ->label('Received Date')
                            ->date()
                            ->nullable(),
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

                TextColumn::make('po_number')
                    ->label('PO Number')
                    ->searchable()
                    ->sortable()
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
                        'success' => 'approved',
                        'warning' => 'pending',
                        'info' => 'received',
                        'danger' => 'cancelled',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'draft' => 'Draft',
                        'pending' => 'Pending',
                        'approved' => 'Approved',
                        'received' => 'Received',
                        'cancelled' => 'Cancelled',
                        default => ucfirst($state),
                    }),

                TextColumn::make('order_date')
                    ->label('Order Date')
                    ->date()
                    ->sortable(),

                TextColumn::make('expected_delivery_date')
                    ->label('Expected Delivery')
                    ->date()
                    ->sortable(),

                TextColumn::make('received_date')
                    ->label('Received Date')
                    ->date()
                    ->sortable(),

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

                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'draft' => 'Draft',
                        'pending' => 'Pending',
                        'approved' => 'Approved',
                        'received' => 'Received',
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
            'index' => Pages\ListPurchaseOrders::route('/'),
            'create' => Pages\CreatePurchaseOrder::route('/create'),
            'edit' => Pages\EditPurchaseOrder::route('/{record}/edit'),
            'view' => Pages\ViewPurchaseOrder::route('/{record}'),
        ];
    }
}
