<?php

declare(strict_types=1);

namespace App\Filament\Resources\AgentResource\Pages;

use App\Filament\Resources\AgentResource;
use App\Models\Agent;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables;
use Illuminate\Database\Eloquent\Builder;

class ListAgents extends ListRecords
{
    protected static string $resource = AgentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Create Agent')
                ->icon('heroicon-o-plus'),
        ];
    }

    protected function getTableQuery(): Builder
    {
        return Agent::query();
    }

    protected function getTableColumns(): array
    {
        return [
            Tables\Columns\TextColumn::make('name')
                ->label('Name')
                ->searchable()
                ->sortable(),

            Tables\Columns\TextColumn::make('code')
                ->label('Agent Code')
                ->sortable()
                ->copyable(),

            Tables\Columns\TextColumn::make('employee.user.name')
                ->label('Related Employee')
                ->searchable()
                ->sortable(),

            Tables\Columns\BadgeColumn::make('status')
                ->label('Status')
                ->colors([
                    'success' => 'active',
                    'warning' => 'inactive',
                    'danger' => 'suspended',
                ])
                ->formatStateUsing(fn (string $state): string => match ($state) {
                    'active' => '🟢 Active',
                    'inactive' => '🔴 Inactive',
                    'suspended' => '🟠 Suspended',
                    default => $state,
                }),
        ];
    }

    protected function getTableFilters(): array
    {
        return [
            Tables\Filters\SelectFilter::make('employee_id')
                ->label('Related Employee')
                ->relationship('employee', 'user.name'),
            Tables\Filters\SelectFilter::make('status')
                ->label('Status')
                ->options([
                    'active' => 'Active',
                    'inactive' => 'Inactive',
                    'suspended' => 'Suspended',
                ]),
        ];
    }
}
