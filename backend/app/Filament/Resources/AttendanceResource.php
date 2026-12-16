<?php

declare(strict_types=1);
use Illuminate\Database\Eloquent\Model;

namespace App\Filament\Resources;

use App\Filament\Resources\AttendanceResource\Pages;
use App\Filament\Resources\AttendanceResource\Widgets;
use App\Models\Attendance;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Tables\Actions\Action;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Filament\Resources\Resource;

class AttendanceResource extends Resource
{
    protected static ?string $model = Attendance::class;

    protected static ?string $navigationIcon = 'heroicon-o-clock';

    protected static ?string $navigationGroup = 'Human Resources';

    protected static ?int $navigationSort = 5;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', Attendance::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', Attendance::class);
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
        return Gate::allows('deleteAny', Attendance::class);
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

                DatePicker::make('date')
                    ->label('Date')
                    ->required()
                    ->displayFormat('Y-m-d'),

                TextInput::make('check_in')
                    ->label('Check In')
                    ->required()
                    ->maxLength(32),

                TextInput::make('check_out')
                    ->label('Check Out')
                    ->maxLength(32),

                Select::make('status')
                    ->label('Status')
                    ->options([
                        'present' => 'Present',
                        'absent' => 'Absent',
                        'late' => 'Late',
                        'half_day' => 'Half Day',
                    ])
                    ->default('present')
                    ->required(),

                TextInput::make('notes')
                    ->label('Notes')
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

                TextColumn::make('date')
                    ->label('Date')
                    ->date('M j, Y')
                    ->sortable(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'present',
                        'warning' => 'late',
                        'info' => 'half_day',
                        'danger' => 'absent',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'present' => '🟢 Present',
                        'absent' => '🔴 Absent',
                        'late' => '🟡 Late',
                        'half_day' => '🟤 Half Day',
                        default => $state,
                    })
                    ->sortable(),

                TextColumn::make('check_in')
                    ->label('Check In')
                    ->time('H:i')
                    ->sortable(),

                TextColumn::make('check_out')
                    ->label('Check Out')
                    ->time('H:i')
                    ->sortable(),

                TextColumn::make('notes')
                    ->label('Notes')
                    ->limit(50)
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('employee_id')
                    ->label('Employee')
                    ->relationship('employee', 'employee_id'),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'present' => 'Present',
                        'absent' => 'Absent',
                        'late' => 'Late',
                        'half_day' => 'Half Day',
                    ]),
            ])
            ->actions([
                Action::make('edit')
                    ->icon('heroicon-o-pencil')
                    ->color('primary')
                    ->authorize(fn (Attendance $record): bool => Gate::allows('update', $record)),

                Action::make('delete')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->authorize(fn (Attendance $record): bool => Gate::allows('delete', $record)),
            ])
            ->bulkActions([
                \Filament\Tables\Actions\BulkActionGroup::make([
                    \Filament\Tables\Actions\DeleteBulkAction::make(),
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
            'index' => Pages\ListAttendances::route('/'),
            'create' => Pages\CreateAttendance::route('/create'),
            'edit' => Pages\EditAttendance::route('/{record}/edit'),
        ];
    }
}