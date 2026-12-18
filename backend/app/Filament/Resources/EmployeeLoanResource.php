<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\EmployeeLoanResource\Pages;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\User;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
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

class EmployeeLoanResource extends Resource
{
    protected static ?string $model = EmployeeLoan::class;

    protected static ?string $navigationIcon = 'heroicon-o-money-bill-wave';

    protected static ?string $navigationGroup = 'Human Resources';

    protected static ?int $navigationSort = 9;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', EmployeeLoan::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', EmployeeLoan::class);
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
        return Gate::allows('deleteAny', EmployeeLoan::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Select::make('employee_id')
                    ->label('Employee')
                    ->relationship('employee', 'user.name')
                    ->searchable()
                    ->preload()
                    ->required(),

                TextInput::make('loan_amount_bdt')
                    ->label('Loan Amount (BDT)')
                    ->numeric()
                    ->prefix('৳')
                    ->required()
                    ->step('0.01'),

                TextInput::make('interest_rate_percent')
                    ->label('Interest Rate (%)')
                    ->numeric()
                    ->default(0.00)
                    ->step('0.01')
                    ->placeholder('e.g., 5.00 for 5%'),

                DatePicker::make('start_date')
                    ->label('Start Date')
                    ->required()
                    ->displayFormat('Y-m-d'),

                DatePicker::make('due_date')
                    ->label('Due Date')
                    ->required()
                    ->displayFormat('Y-m-d'),

                Select::make('status')
                    ->label('Status')
                    ->options([
                        'active' => 'Active',
                        'repaid' => 'Repaid',
                        'defaulted' => 'Defaulted',
                        'written_off' => 'Written Off',
                    ])
                    ->default('active')
                    ->required(),

                Textarea::make('purpose')
                    ->label('Purpose')
                    ->maxLength(256)
                    ->rows(3)
                    ->placeholder('Optional - reason for the loan'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('employee.user.name')
                    ->label('Employee Name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('loan_amount_bdt')
                    ->label('Loan Amount')
                    ->money('BDT')
                    ->sortable(),

                TextColumn::make('interest_rate_percent')
                    ->label('Interest Rate (%)')
                    ->sortable(),

                TextColumn::make('start_date')
                    ->label('Start Date')
                    ->date('M j, Y')
                    ->sortable(),

                TextColumn::make('due_date')
                    ->label('Due Date')
                    ->date('M j, Y')
                    ->sortable(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'active',
                        'primary' => 'repaid',
                        'danger' => 'defaulted',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'active' => '🟢 Active',
                        'repaid' => '✅ Repaid',
                        'defaulted' => '🔴 Defaulted',
                        'written_off' => '🟫 Written Off',
                        default => $state,
                    }),
            ])
            ->filters([
                SelectFilter::make('employee_id')
                    ->label('Employee')
                    ->relationship('employee', 'user.name'),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'active' => 'Active',
                        'repaid' => 'Repaid',
                        'defaulted' => 'Defaulted',
                        'written_off' => 'Written Off',
                    ]),
            ])
            ->actions([
                Action::make('view')
                    ->icon('heroicon-o-eye')
                    ->color('primary')
                    ->action(function (EmployeeLoan $record): void {
                        $employee = $record->employee;
                        $user = $employee instanceof Employee ? $employee->user : null;
                        $employeeName = $user instanceof User ? $user->name : 'N/A';

                        Notification::make()
                            ->title('Loan Details')
                            ->body("Employee: {$employeeName}\nAmount: {$record->loan_amount_bdt} BDT\nStatus: {$record->status}")
                            ->info()
                            ->send();
                    }),

                Action::make('repay')
                    ->icon('heroicon-o-arrow-path')
                    ->color('success')
                    ->action(function (EmployeeLoan $record): void {
                        // Trigger repayment flow
                        Notification::make()
                            ->title('Loan Repayment')
                            ->body("Starting repayment flow for loan of {$record->loan_amount_bdt} BDT")
                            ->warning()
                            ->send();
                    }),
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
            'index' => Pages\ListEmployeeLoans::route('/'),
            'create' => Pages\CreateEmployeeLoan::route('/create'),
            'edit' => Pages\EditEmployeeLoan::route('/{record}/edit'),
        ];
    }
}
