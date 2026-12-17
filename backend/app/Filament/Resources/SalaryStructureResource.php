<?php

declare(strict_types=1);

namespace App\Filament\Resources;


use Filament\Tables;
use App\Filament\Resources\SalaryStructureResource\Pages;
use App\Models\SalaryStructure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\BulkActionGroup;
use Filament\Tables\Actions\DeleteBulkAction;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class SalaryStructureResource extends Resource
{
    protected static ?string $model = SalaryStructure::class;

    protected static ?string $navigationIcon = 'heroicon-o-dollar-sign';

    protected static ?string $navigationGroup = 'Human Resources';

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        // Strict confidentiality: only SuperAdmin, BillingAuditor, BillingClerk can view salary structures.
        // Technicians (NocEngineer, ResellerAgent, Reseller) are strictly denied.
        return Gate::allows('viewAny', SalaryStructure::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', SalaryStructure::class);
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
        return Gate::allows('deleteAny', SalaryStructure::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Select::make('designation_id')
                    ->label('Designation')
                    ->relationship('designation', 'name')
                    ->searchable()
                    ->preload(),

                TextInput::make('basic_salary')
                    ->label('Basic Salary')
                    ->required()
                    ->numeric()
                    ->step(0.01),

                TextInput::make('grade_pay')
                    ->label('Grade Pay')
                    ->numeric()
                    ->step(0.01)
                    ->default(0),

                TextInput::make('allowances')
                    ->label('Allowances')
                    ->numeric()
                    ->step(0.01)
                    ->default(0),

                TextInput::make('deductions')
                    ->label('Deductions')
                    ->numeric()
                    ->step(0.01)
                    ->default(0),

                Select::make('tax_slab')
                    ->label('Tax Slab')
                    ->required()
                    ->options([
                        'slab_1' => 'Slab 1 (Up to 20k)',
                        'slab_2' => 'Slab 2 (20k - 50k)',
                        'slab_3' => 'Slab 3 (50k - 1Lakhs)',
                        'slab_4' => 'Slab 4 (Above 1Lakhs)',
                    ]),

                DatePicker::make('effective_from')
                    ->label('Effective From')
                    ->required()
                    ->native(false)
                    ->displayFormat('Y-m-d')
                    ->maxDate(now()),

                Toggle::make('is_active')
                    ->label('Active')
                    ->default(true),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('designation.name')
                    ->label('Designation')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('basic_salary')
                    ->label('Basic Salary')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('grade_pay')
                    ->label('Grade Pay')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('allowances')
                    ->label('Allowances')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('deductions')
                    ->label('Deductions')
                    ->money('BDT')
                    ->sortable(),

                BadgeColumn::make('is_active')
                    ->label('Status')
                    ->colors([
                        'success' => 'true',
                        'danger' => 'false',
                    ])
                    ->sortable(),

                TextColumn::make('tax_slab')
                    ->label('Tax Slab')
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('updated_at')
                    ->label('Updated')
                    ->dateTime('M j, Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('designation_id')
                    ->label('Designation')
                    ->relationship('designation', 'name'),
                SelectFilter::make('tax_slab')
                    ->label('Tax Slab')
                    ->options([
                        'slab_1' => 'Slab 1 (Up to 20k)',
                        'slab_2' => 'Slab 2 (20k - 50k)',
                        'slab_3' => 'Slab 3 (50k - 1Lakhs)',
                        'slab_4' => 'Slab 4 (Above 1Lakhs)',
                    ]),
                SelectFilter::make('is_active')
                    ->label('Status')
                    ->options([
                        'true' => 'Active',
                        'false' => 'Inactive',
                    ]),
            ])
            ->actions([
                Action::make('edit')
                    ->icon('heroicon-o-pencil')
                    ->color('primary')
                    ->authorize(fn (SalaryStructure $record): bool => Gate::allows('update', $record)),

                Action::make('delete')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->authorize(fn (SalaryStructure $record): bool => Gate::allows('delete', $record)),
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
            'index' => Pages\ListSalaryStructures::route('/'),
            'create' => Pages\CreateSalaryStructure::route('/create'),
            'edit' => Pages\EditSalaryStructure::route('/{record}/edit'),
        ];
    }
}
