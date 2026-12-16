<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use Illuminate\Database\Eloquent\Model;
use App\Filament\Resources\EmployeeDepartmentResource\Pages;
use App\Models\EmployeeDepartment;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\BulkActionGroup;
use Filament\Tables\Actions\DeleteBulkAction;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class EmployeeDepartmentResource extends Resource
{
    protected static ?string $model = EmployeeDepartment::class;

    protected static ?string $navigationIcon = 'heroicon-o-building';

    protected static ?string $navigationGroup = 'Human Resources';

    protected static ?int $navigationSort = 7;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', EmployeeDepartment::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', EmployeeDepartment::class);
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
        return Gate::allows('deleteAny', EmployeeDepartment::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                TextInput::make('name')
                    ->label('Department Name')
                    ->required()
                    ->maxLength(256),

                TextInput::make('code')
                    ->label('Department Code')
                    ->maxLength(32)
                    ->unique(ignoreRecord: true),

                TextInput::make('description')
                    ->label('Description')
                    ->maxLength(512),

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
                TextColumn::make('name')
                    ->label('Department Name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('code')
                    ->label('Department Code')
                    ->sortable(),

                TextColumn::make('employees_count')
                    ->label('Employee Count')
                    ->countsRelations('employees')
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
                    ->authorize(fn (EmployeeDepartment $record): bool => Gate::allows('update', $record)),

                Action::make('delete')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->authorize(fn (EmployeeDepartment $record): bool => Gate::allows('delete', $record)),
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
            'index' => Pages\ListEmployeeDepartments::route('/'),
            'create' => Pages\CreateEmployeeDepartment::route('/create'),
            'edit' => Pages\EditEmployeeDepartment::route('/{record}/edit'),
        ];
    }
}