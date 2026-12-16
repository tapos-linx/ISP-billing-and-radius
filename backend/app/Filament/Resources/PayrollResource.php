<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\PayrollResource\Pages;
use App\Models\Payroll;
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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class PayrollResource extends Resource
{
    protected static ?string $model = Payroll::class;

    protected static ?string $navigationIcon = 'heroicon-o-briefcase';

    protected static ?string $navigationGroup = 'Human Resources';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        // Strict confidentiality: only SuperAdmin, BillingAuditor, BillingClerk can view payroll data.
        // Salaries are never exposed to technicians (NocEngineer, ResellerAgent, Reseller).
        return Gate::allows('viewAny', Payroll::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', Payroll::class);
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
        return Gate::allows('deleteAny', Payroll::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Select::make('employee_id')
                    ->label('Employee')
                    ->relationship('employee', 'employee_id')
                    ->searchable()
                    ->preload(),

                Select::make('salary_structure_id')
                    ->label('Salary Structure')
                    ->relationship('salaryStructure', 'basic_salary')
                    ->searchable()
                    ->preload(),

                TextInput::make('period_start')
                    ->label('Period Start')
                    ->required()
                    ->displayFormat('Y-m-d')

                    ->datePickerOptions([
                        'year' => date('Y'),
                        'month' => [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12],
                    ])

                    ->disableDatePickerFuture(),

                TextInput::make('period_end')
                    ->label('Period End')
                    ->required()
                    ->displayFormat('Y-m-d')

                    ->datePickerOptions([
                        'year' => date('Y'),
                        'month' => [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12],
                    ])

                    ->disableDatePickerFuture(),

                TextInput::make('gross_salary')
                    ->label('Gross Salary')
                    ->required()
                    ->numeric()
                    ->decimalPlaces(2)

                    ->currency('BDT'),

                TextInput::make('net_salary')
                    ->label('Net Salary')
                    ->required()
                    ->numeric()
                    ->decimalPlaces(2)

                    ->currency('BDT'),

                TextInput::make('tax_amount')
                    ->label('Tax Amount')
                    ->required()
                    ->numeric()
                    ->decimalPlaces(2)

                    ->currency('BDT'),

                Select::make('status')
                    ->label('Status')
                    ->options([
                        'pending' => 'Pending',
                        'processed' => 'Processed',
                        'paid' => 'Paid',
                        'failed' => 'Failed',
                    ])
                    ->default('pending')
                    ->required(),

                TextInput::make('payment_method')
                    ->label('Payment Method')
                    ->maxLength(64)
                    ->nullable(),

                DatePicker::make('paid_at')
                    ->label('Paid At')
                    ->displayFormat('Y-m-d')

                    ->datePickerOptions([
                        'year' => date('Y'),
                        'month' => [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12],
                    ])

                    ->disableDatePickerFuture()
                    ->nullable(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('employee.employee_id')
                    ->label('Employee ID')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('salaryStructure.basic_salary')
                    ->label('Basic Salary')
                    ->numeric()
                    ->currency('BDT')
                    ->sortable(),

                TextColumn::make('gross_salary')
                    ->label('Gross Salary')
                    ->numeric()
                    ->currency('BDT')
                    ->sortable(),

                TextColumn::make('net_salary')
                    ->label('Net Salary')
                    ->numeric()
                    ->currency('BDT')
                    ->sortable(),

                TextColumn::make('tax_amount')
                    ->label('Tax Amount')
                    ->numeric()
                    ->currency('BDT')
                    ->sortable(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'processed',
                        'warning' => 'pending',
                        'info' => 'paid',
                        'danger' => 'failed',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'processed' => '✅ Processed',
                        'pending' => '⏳ Pending',
                        'paid' => '🟢 Paid',
                        'failed' => '🔴 Failed',
                        default => $state,
                    })
                    ->sortable(),

                TextColumn::make('payment_method')
                    ->label('Payment Method')
                    ->sortable(),

                TextColumn::make('paid_at')
                    ->label('Paid At')
                    ->date('M j, Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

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
                SelectFilter::make('employee_id')
                    ->label('Employee')
                    ->relationship('employee', 'employee_id'),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'pending' => 'Pending',
                        'processed' => 'Processed',
                        'paid' => 'Paid',
                        'failed' => 'Failed',
                    ]),
            ])
            ->actions([
                Action::make('edit')
                    ->icon('heroicon-o-pencil')
                    ->color('primary')
                    ->authorize(fn (Payroll $record): bool => Gate::allows('update', $record)),

                Action::make('delete')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->authorize(fn (Payroll $record): bool => Gate::allows('delete', $record)),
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
            'index' => Pages\ListPayrolls::route('/'),
            'create' => Pages\CreatePayroll::route('/create'),
            'edit' => Pages\EditPayroll::route('/{record}/edit'),
        ];
    }
}
