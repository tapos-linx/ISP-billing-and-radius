<?php

declare(strict_types=1);

namespace App\Filament\Resources\LedgerAccountResource\Pages;

use App\Filament\Resources\LedgerAccountResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables;
use Filament\Tables\Actions\CreateAction;
use Illuminate\Database\Eloquent\Builder;

class ListLedgerAccounts extends ListRecords
{
    protected static string $resource = LedgerAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Create Account')
                ->icon('heroicon-o-plus'),
        ];
    }

    protected function getTableQuery(): Builder
    {
        return LedgerAccount::query();
    }

    protected function getTableColumns(): array
    {
        return [
            Tables\Columns\TextColumn::make('code')
                ->label('Code')
                ->sortable()
                ->searchable(),

            Tables\Columns\TextColumn::make('name')
                ->label('Name')
                ->sortable(),

            Tables\Columns\BadgeColumn::make('type')
                ->label('Type')
                ->colors([
                    'success' => 'asset',
                    'primary' => 'liability',
                    'warning' => 'revenue',
                    'danger' => 'expense',
                ])
                ->formatStateUsing(fn (string $state): string => match ($state) {
                    'asset' => 'Asset',
                    'liability' => 'Liability',
                    'revenue' => 'Revenue',
                    'expense' => 'Expense',
                    default => ucfirst($state),
                }),

            Tables\Columns\BadgeColumn::make('normal_balance')
                ->label('Normal Balance')
                ->colors([
                    'success' => 'debit',
                    'danger' => 'credit',
                ])
                ->formatStateUsing(fn (string $state): string => match ($state) {
                    'debit' => 'Debit',
                    'credit' => 'Credit',
                    default => ucfirst($state),
                }),

            Tables\Columns\BooleanColumn::make('is_active')
                ->label('Active'),

            Tables\Columns\TextColumn::make('created_at')
                ->label('Created')
                ->dateTime('M j, Y')
                ->sortable(),
        ];
    }

    protected function getTableFilters(): array
    {
        return [
            Tables\Filters\SelectFilter::make('type')
                ->label('Type')
                ->options([
                    'asset' => 'Asset',
                    'liability' => 'Liability',
                    'revenue' => 'Revenue',
                    'expense' => 'Expense',
                ]),

            Tables\Filters\SelectFilter::make('normal_balance')
                ->label('Normal Balance')
                ->options([
                    'debit' => 'Debit',
                    'credit' => 'Credit',
                ]),

            Tables\Filters\SelectFilter::make('is_active')
                ->label('Active')
                ->boolean(),
        ];
    }
}
