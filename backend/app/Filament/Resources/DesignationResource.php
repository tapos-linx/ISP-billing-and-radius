<?php

declare(strict_types=1);

namespace App\Filament\Resources;


use Filament\Tables;
use App\Filament\Resources\DesignationResource\Pages;
use App\Models\Designation;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\BulkActionGroup;
use Filament\Tables\Actions\DeleteBulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class DesignationResource extends Resource
{
    protected static ?string $model = Designation::class;

    protected static ?string $navigationIcon = 'heroicon-o-star';

    protected static ?string $navigationGroup = 'Human Resources';

    protected static ?int $navigationSort = 6;

    public static function canViewAny(): bool
    {
        // All roles with `designations.view` permission can view designations.
        // Technicians (NocEngineer, ResellerAgent) are denied at the policy level
        // (no `designations.view` grant) — matches RBAC matrix.
        return Gate::allows('viewAny', Designation::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', Designation::class);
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
        return Gate::allows('deleteAny', Designation::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                TextInput::make('name')
                    ->label('Designation Name')
                    ->required()
                    ->maxLength(256),

                TextInput::make('code')
                    ->label('Designation Code')
                    ->maxLength(32)
                    ->unique(ignoreRecord: true),

                TextInput::make('level')
                    ->label('Level')
                    ->maxLength(32)
                    ->nullable(),

                TextInput::make('description')
                    ->label('Description')
                    ->maxLength(512)
                    ->nullable(),

                Select::make('tenant_id')
                    ->label('Tenant')
                    ->relationship('tenant', 'name')
                    ->searchable()
                    ->preload(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->label('Code')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('name')
                    ->label('Designation Name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('level')
                    ->label('Level')
                    ->sortable(),

                TextColumn::make('employees_count')
                    ->label('Employee Count')
                    ->getStateUsing(function (Designation $record): int {
                        return $record->employees()->count();
                    })
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->relationship('tenant', 'name'),
            ])
            ->actions([
                Action::make('edit')
                    ->icon('heroicon-o-pencil')
                    ->color('primary')
                    ->authorize(fn (Designation $record): bool => Gate::allows('update', $record)),

                Action::make('delete')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->authorize(fn (Designation $record): bool => Gate::allows('delete', $record)),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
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
            'index' => Pages\ListDesignations::route('/'),
            'create' => Pages\CreateDesignation::route('/create'),
            'edit' => Pages\EditDesignation::route('/{record}/edit'),
        ];
    }
}
