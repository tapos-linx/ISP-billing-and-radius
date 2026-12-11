<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\PackageResource\Pages;
use App\Models\Package;
use App\Services\Rbac\RbacService;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PackageResource extends Resource
{
    protected static ?string $model = Package::class;

    protected static ?string $navigationIcon = 'heroicon-o-box';

    protected static ?string $navigationGroup = 'Configuration';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        return auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public static function canEdit(Model $record): bool
    {
        return auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public static function canDelete(Model $record): bool
    {
        return auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public static function canDeleteAny(): bool
    {
        return auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('tenant_id', auth()->user()?->tenant_id ?? null);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Package Information')
                    ->schema([
                        TextInput::make('name')
                            ->label('Name')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),

                        TextInput::make('rate_limit')
                            ->label('Rate Limit')
                            ->required()
                            ->maxLength(32),

                        TextInput::make('price_bdt')
                            ->label('Price (BDT)')
                            ->required()
                            ->numeric()
                            ->step(0.01),

                        TextInput::make('validity_days')
                            ->label('Validity (Days)')
                            ->required()
                            ->numeric(),

                        TextInput::make('data_limit_gb')
                            ->label('Data Limit (GB)')
                            ->required()
                            ->numeric(),

                        TextInput::make('description')
                            ->label('Description')
                            ->maxLength(500),

                        Select::make('vat_rate_percent')
                            ->label('VAT Rate %')
                            ->options([
                                '5.00' => '5%',
                                '15.00' => '15%',
                                '20.00' => '20%',
                            ])
                            ->default('5.00')
                            ->required(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Name')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('rate_limit')
                    ->label('Rate Limit')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('price_bdt')
                    ->label('Price (BDT)')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('validity_days')
                    ->label('Validity (Days)')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('data_limit_gb')
                    ->label('Data Limit (GB)')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('vat_rate_percent')
                    ->label('VAT Rate %')
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('vat_rate_percent')
                    ->label('VAT Rate %')
                    ->options([
                        '5.00' => '5%',
                        '15.00' => '15%',
                        '20.00' => '20%',
                    ]),
            ])
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon('heroicon-o-eye')
                    ->url(fn (Package $record): string => $this->getResource()::getUrl('view', ['record' => $record->package_id])),

                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('name');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPackage::route('/'),
            'create' => Pages\CreatePackage::route('/create'),
            'edit' => Pages\EditPackage::route('/{record}/edit'),
            'view' => Pages\ViewPackage::route('/{record}'),
        ];
    }
}
