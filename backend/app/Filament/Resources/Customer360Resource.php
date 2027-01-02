<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\Customer360Resource\Pages;
use App\Models\Subscriber;
use App\Services\Rbac\RbacService;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Customer360Resource extends Resource
{
    protected static ?string $model = Subscriber::class;

    protected static ?string $navigationIcon = 'heroicon-o-user-group';

    protected static ?string $navigationGroup = 'Customer';

    protected static ?int $navigationSort = 1;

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
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $tenantId = auth()->user()?->tenant_id;

        if ($tenantId !== null) {
            return $query->where('tenant_id', $tenantId);
        }

        return $query;
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Customer 360 Dashboard')
                    ->schema([
                        // Subscriber info will be populated dynamically
                        TextInput::make('subscriber_id')
                            ->label('Subscriber ID')
                            ->disabled(),

                        TextInput::make('username')
                            ->label('Username')
                            ->disabled(),

                        TextInput::make('tenant_id')
                            ->label('Tenant ID')
                            ->disabled(),

                        // Quick action triggers / results will be shown here
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('subscriber_id')
                    ->label('Subscriber ID')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('username')
                    ->label('Username')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->sortable(),

                TextColumn::make('tariff.name')
                    ->label('Current Plan')
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color('primary'),

                TextColumn::make('pro_rata_balance')
                    ->label('Pro-Rata Balance (BDT)')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Joined')
                    ->dateTime('M j, Y')
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->actions(Pages\ListCustomer360::getQuickActions())
            ->bulkActions([
                //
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
            'index' => Pages\ListCustomer360::route('/'),
        ];
    }
}
