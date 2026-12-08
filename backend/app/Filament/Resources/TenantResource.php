<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\TenantResource\Pages;
use App\Models\Tenant;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Filament\Tables\Table;

class TenantResource extends Resource
{
    protected static ?string $model = Tenant::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?string $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 1;

    public static function canViewAny(): bool
    {
        return auth()->user()?->role === \App\Services\Rbac\RbacService::ROLE_SUPER_ADMIN;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->role === \App\Services\Rbac\RbacService::ROLE_SUPER_ADMIN;
    }

    public static function canEdit(Model $record): bool
    {
        return auth()->user()?->role === \App\Services\Rbac\RbacService::ROLE_SUPER_ADMIN;
    }

    public static function canDelete(Model $record): bool
    {
        return auth()->user()?->role === \App\Services\Rbac\RbacService::ROLE_SUPER_ADMIN;
    }

    public static function canDeleteAny(): bool
    {
        return auth()->user()?->role === \App\Services\Rbac\RbacService::ROLE_SUPER_ADMIN;
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Tenant Information')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('name')
                                ->label('Tenant Name')
                                ->required()
                                ->maxLength(128)
                                ->unique(ignoreRecord: true)
                                ->placeholder('e.g., Dhaka North ISP'),

                            TextInput::make('code')
                                ->label('Tenant Code')
                                ->required()
                                ->maxLength(32)
                                ->unique(ignoreRecord: true)
                                ->placeholder('e.g., dhaka_north'),

                            Select::make('type')
                                ->label('Tenant Type')
                                ->options([
                                    'isp' => 'ISP / Operator',
                                    'reseller' => 'Reseller / Sub-brand',
                                    'enterprise' => 'Enterprise Customer',
                                    'wholesale' => 'Wholesale Carrier',
                                ])
                                ->default('isp')
                                ->required(),

                            Select::make('status')
                                ->label('Status')
                                ->options([
                                    'active' => 'Active',
                                    'suspended' => 'Suspended',
                                    'pending' => 'Pending Setup',
                                ])
                                ->default('active')
                                ->required(),

                            TextInput::make('contact_email')
                                ->label('Contact Email')
                                ->email()
                                ->maxLength(255),

                            TextInput::make('contact_phone')
                                ->label('Contact Phone')
                                ->maxLength(32),

                            Textarea::make('address')
                                ->label('Address')
                                ->rows(2)
                                ->columnSpanFull(),
                        ]),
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

                TextColumn::make('code')
                    ->label('Code')
                    ->searchable()
                    ->sortable()
                    ->copyable(),

                BadgeColumn::make('type')
                    ->label('Type')
                    ->colors([
                        'primary' => 'isp',
                        'warning' => 'reseller',
                        'info' => 'enterprise',
                        'success' => 'wholesale',
                    ]),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'active',
                        'danger' => 'suspended',
                        'warning' => 'pending',
                    ]),

                TextColumn::make('contact_email')
                    ->label('Contact Email')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('subscribers_count')
                    ->label('Subscribers')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('type')
                    ->options([
                        'isp' => 'ISP / Operator',
                        'reseller' => 'Reseller / Sub-brand',
                        'enterprise' => 'Enterprise Customer',
                        'wholesale' => 'Wholesale Carrier',
                    ]),
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'active' => 'Active',
                        'suspended' => 'Suspended',
                        'pending' => 'Pending Setup',
                    ]),
            ])
            ->actions([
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
            'index' => Pages\ListTenants::route('/'),
            'create' => Pages\CreateTenant::route('/create'),
            'edit' => Pages\EditTenant::route('/{record}/edit'),
        ];
    }
}
