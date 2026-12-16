<?php

declare(strict_types=1);

namespace App\Filament\Resources\AgentCommissionResource\Pages;

use App\Filament\Resources\AgentCommissionResource;
use App\Models\AgentCommission;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables;
use Illuminate\Database\Eloquent\Builder;

class ListAgentCommissions extends ListRecords
{
    protected static string $resource = AgentCommissionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Create Commission')
                ->icon('heroicon-o-plus'),
        ];
    }

    protected function getTableQuery(): Builder
    {
        return AgentCommission::query();
    }

    protected function getTableColumns(): array
    {
        return [
            Tables\Columns\TextColumn::make('agent.name')
                ->label('Agent Name')
                ->searchable()
                ->sortable(),

            Tables\Columns\TextColumn::make('invoice.invoice_id')
                ->label('Invoice ID')
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),

            Tables\Columns\TextColumn::make('commission_amount_bdt')
                ->label('Commission Amount')
                ->money('BDT')
                ->sortable(),

            Tables\Columns\TextColumn::make('net_payable_bdt')
                ->label('Net Payable')
                ->money('BDT')
                ->sortable(),

            Tables\Columns\SelectColumn::make('commission_type')
                ->label('Commission Type')
                ->options([
                    'percentage' => 'Percentage-based',
                    'fixed' => 'Fixed Amount',
                ])
                ->sortable(),

            Tables\Columns\TextColumn::make('commission_rate_percent')
                ->label('Rate (%)')
                ->sortable(),

            Tables\Columns\BadgeColumn::make('status')
                ->label('Status')
                ->colors([
                    'primary' => 'pending',
                    'success' => 'paid',
                    'danger' => 'reversed',
                ])
                ->formatStateUsing(fn (string $state): string => match ($state) {
                    'pending' => '🟡 Pending',
                    'paid' => '✅ Paid',
                    'reversed' => '🟫 Reversed',
                    default => $state,
                }),
        ];
    }

    protected function getTableFilters(): array
    {
        return [
            Tables\Filters\SelectFilter::make('agent_id')
                ->label('Agent')
                ->relationship('agent', 'name'),
            Tables\Filters\SelectFilter::make('commission_type')
                ->label('Commission Type')
                ->options([
                    'percentage' => 'Percentage-based',
                    'fixed' => 'Fixed Amount',
                ]),
            Tables\Filters\SelectFilter::make('status')
                ->label('Status')
                ->options([
                    'pending' => 'Pending',
                    'paid' => 'Paid',
                    'reversed' => 'Reversed',
                ]),
        ];
    }
}
