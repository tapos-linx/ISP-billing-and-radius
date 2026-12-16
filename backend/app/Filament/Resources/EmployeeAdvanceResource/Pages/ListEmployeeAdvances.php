<?php

declare(strict_types=1);

namespace App\Filament\Resources\EmployeeAdvanceResource\Pages;

use App\Filament\Resources\EmployeeAdvanceResource;
use App\Models\EmployeeAdvance;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables;
use Illuminate\Database\Eloquent\Builder;

class ListEmployeeAdvances extends ListRecords
{
    protected static string $resource = EmployeeAdvanceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Create Advance')
                ->icon('heroicon-o-plus'),
        ];
    }

    protected function getTableQuery(): Builder
    {
        return EmployeeAdvance::query();
    }

    protected function getTableColumns(): array
    {
        return [
            Tables\Columns\TextColumn::make('employee.user.name')
                ->label('Employee Name')
                ->searchable()
                ->sortable(),

            Tables\Columns\TextColumn::make('advance_amount_bdt')
                ->label('Advance Amount')
                ->money('BDT')
                ->sortable(),

            Tables\Columns\TextColumn::make('interest_rate_percent')
                ->label('Interest Rate (%)')
                ->sortable(),

            Tables\Columns\TextColumn::make('advance_date')
                ->label('Advance Date')
                ->date('M j, Y')
                ->sortable(),

            Tables\Columns\TextColumn::make('due_date')
                ->label('Due Date')
                ->date('M j, Y')
                ->sortable(),

            Tables\Columns\BadgeColumn::make('status')
                ->label('Status')
                ->colors([
                    'success' => 'active',
                    'primary' => 'repaid',
                    'danger' => 'written_off',
                ])
                ->formatStateUsing(fn (string $state): string => match ($state) {
                    'active' => '🟢 Active',
                    'repaid' => '✅ Repaid',
                    'written_off' => '🟫 Written Off',
                    default => $state,
                }),
        ];
    }

    protected function getTableFilters(): array
    {
        return [
            Tables\Filters\SelectFilter::make('employee_id')
                ->label('Employee')
                ->relationship('employee', 'user.name'),
            Tables\Filters\SelectFilter::make('status')
                ->label('Status')
                ->options([
                    'active' => 'Active',
                    'repaid' => 'Repaid',
                    'written_off' => 'Written Off',
                ]),
        ];
    }
}
