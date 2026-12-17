<?php

declare(strict_types=1);

namespace App\Filament\Resources;


use Filament\Tables;
use App\Filament\Resources\VendorResource\Pages;
use App\Models\Vendor;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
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

class VendorResource extends Resource
{
    protected static ?string $model = Vendor::class;

    protected static ?string $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', Vendor::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', Vendor::class);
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
        return Gate::allows('deleteAny', Vendor::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Vendor Details')
                    ->schema([
                        TextInput::make('vendor_code')
                            ->label('Vendor Code')
                            ->maxLength(32)
                            ->unique(ignoreRecord: true)
                            ->required()
                            ->placeholder('e.g., VSOL, MIKROTIK, CISCO'),

                        TextInput::make('vendor_name')
                            ->label('Vendor Name')
                            ->required()
                            ->maxLength(191),

                        TextInput::make('contact_person')
                            ->label('Contact Person')
                            ->maxLength(191)
                            ->placeholder('Primary contact at vendor'),

                        TextInput::make('email')
                            ->label('Email')
                            ->email()
                            ->maxLength(191)
                            ->placeholder('contact@vendor.com'),

                        TextInput::make('phone')
                            ->label('Phone')
                            ->maxLength(32)
                            ->placeholder('e.g., +8801700123456'),

                        TextInput::make('address')
                            ->label('Address')
                            ->maxLength(255)
                            ->placeholder('Street, City, Country'),

                        TextInput::make('tax_id')
                            ->label('Tax ID')
                            ->maxLength(64)
                            ->placeholder('TIN, VAT Reg number, etc.'),

                        Select::make('currency')
                            ->label('Currency')
                            ->options([
                                'BDT' => 'BDT (Taka)',
                                'USD' => 'USD',
                                'EUR' => 'EUR',
                            ])
                            ->required()
                            ->default('BDT'),

                        Toggle::make('is_active')
                            ->label('Active')
                            ->default(true),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('vendor_code')
                    ->label('Vendor Code')
                    ->searchable()
                    ->sortable()
                    ->limit(10),

                TextColumn::make('vendor_name')
                    ->label('Vendor Name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('contact_person')
                    ->label('Contact Person')
                    ->limit(10),

                TextColumn::make('email')
                    ->label('Email')
                    ->limit(10),

                TextColumn::make('phone')
                    ->label('Phone')
                    ->limit(10),

                BadgeColumn::make('is_active')
                    ->label('Status')
                    ->colors([
                        'success' => 'active',
                        'danger' => 'inactive',
                    ])
                    ->formatStateUsing(fn (string $state): string => $state ? 'Active' : 'Inactive'),

                TextColumn::make('currency')
                    ->label('Currency')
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
                SelectFilter::make('is_active')
                    ->label('Status')
                    ->options([
                        '1' => 'Active',
                        '0' => 'Inactive',
                    ]),

                SelectFilter::make('currency')
                    ->label('Currency')
                    ->options([
                        'BDT' => 'BDT (Taka)',
                        'USD' => 'USD',
                        'EUR' => 'EUR',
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
            ->defaultSort('vendor_code', 'asc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVendors::route('/'),
            'create' => Pages\CreateVendor::route('/create'),
            'edit' => Pages\EditVendor::route('/{record}/edit'),
            'view' => Pages\ViewVendor::route('/{record}'),
        ];
    }
}
