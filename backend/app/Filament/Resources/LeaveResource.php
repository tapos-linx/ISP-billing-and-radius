<?php

declare(strict_types=1);

namespace App\Filament\Resources;


use Filament\Tables;
use App\Filament\Resources\LeaveResource\Pages;
use App\Models\Leave;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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

class LeaveResource extends Resource
{
    protected static ?string $model = Leave::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationGroup = 'Human Resources';

    protected static ?int $navigationSort = 4;

    public static function canViewAny(): bool
    {
        // All roles with `leaves.view` permission can view leave records.
        // Salary/payroll confidentiality does not apply to leave data.
        return Gate::allows('viewAny', Leave::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', Leave::class);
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
        return Gate::allows('deleteAny', Leave::class);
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

                DatePicker::make('start_date')
                    ->label('Start Date')
                    ->required()
                    ->displayFormat('Y-m-d'),

                DatePicker::make('end_date')
                    ->label('End Date')
                    ->required()
                    ->displayFormat('Y-m-d'),

                Select::make('leave_type')
                    ->label('Leave Type')
                    ->required()
                    ->options([
                        'casual' => 'Casual Leave',
                        'sick' => 'Sick Leave',
                        'earned' => 'Earned/Annual Leave',
                        'half' => 'Half Day Leave',
                        'unpaid' => 'Unpaid Leave',
                    ]),

                TextInput::make('days_requested')
                    ->label('Days Requested')
                    ->numeric()
                    ->default(1)
                    ->required(),

                Select::make('approved_by')
                    ->label('Approved By')
                    ->relationship('approver', 'name')
                    ->searchable()
                    ->nullable(),

                Textarea::make('reason')
                    ->label('Reason')
                    ->rows(3)
                    ->maxLength(512)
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

                TextColumn::make('leave_type')
                    ->label('Leave Type')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('start_date')
                    ->label('Start Date')
                    ->date('M j, Y')
                    ->sortable(),

                TextColumn::make('end_date')
                    ->label('End Date')
                    ->date('M j, Y')
                    ->sortable(),

                TextColumn::make('days_requested')
                    ->label('Days')
                    ->numeric()
                    ->sortable(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'approved',
                        'warning' => 'pending',
                        'info' => 'rejected',
                        'danger' => 'cancelled',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'approved' => '✅ Approved',
                        'pending' => '⏳ Pending',
                        'rejected' => '❌ Rejected',
                        'cancelled' => 'Cancelled',
                        default => $state,
                    })
                    ->sortable(),

                TextColumn::make('approved_by.name')
                    ->label('Approved By')
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('employee_id')
                    ->label('Employee')
                    ->relationship('employee', 'employee_id'),
                SelectFilter::make('leave_type')
                    ->label('Leave Type')
                    ->options([
                        'casual' => 'Casual Leave',
                        'sick' => 'Sick Leave',
                        'earned' => 'Earned/Annual Leave',
                        'half' => 'Half Day Leave',
                        'unpaid' => 'Unpaid Leave',
                    ]),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'approved' => 'Approved',
                        'pending' => 'Pending',
                        'rejected' => 'Rejected',
                        'cancelled' => 'Cancelled',
                    ]),
            ])
            ->actions([
                Action::make('edit')
                    ->icon('heroicon-o-pencil')
                    ->color('primary')
                    ->authorize(fn (Leave $record): bool => Gate::allows('update', $record)),

                Action::make('delete')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->authorize(fn (Leave $record): bool => Gate::allows('delete', $record)),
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
            'index' => Pages\ListLeaves::route('/'),
            'create' => Pages\CreateLeave::route('/create'),
            'edit' => Pages\EditLeave::route('/{record}/edit'),
        ];
    }
}
