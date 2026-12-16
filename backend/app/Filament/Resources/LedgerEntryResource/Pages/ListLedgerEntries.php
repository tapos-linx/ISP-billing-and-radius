<?php

declare(strict_types=1);

namespace App\Filament\Resources\LedgerEntryResource\Pages;

use App\Filament\Resources\LedgerEntryResource;
use App\Models\LedgerEntry;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables;
use Illuminate\Database\Eloquent\Builder;

class ListLedgerEntries extends ListRecords
{
    protected static string $resource = LedgerEntryResource::class;

    protected function getTableQuery(): Builder
    {
        return LedgerEntry::query();
    }

    protected function getTableColumns(): array
    {
        return [
            Tables\Columns\TextColumn::make('journal_entry_id')
                ->label('Journal ID')
                ->sortable()
                ->searchable()
                ->copyable(),

            Tables\Columns\TextColumn::make('account.code')
                ->label('Account Code')
                ->sortable()
                ->searchable(),

            Tables\Columns\TextColumn::make('account.name')
                ->label('Account Name')
                ->sortable(),

            Tables\Columns\TextColumn::make('debit_bdt')
                ->label('Debit BDT')
                ->money('BDT')
                ->sortable(),

            Tables\Columns\TextColumn::make('credit_bdt')
                ->label('Credit BDT')
                ->money('BDT')
                ->sortable(),

            Tables\Columns\TextColumn::make('description')
                ->label('Description')
                ->sortable()
                ->searchable(),

            Tables\Columns\TextColumn::make('tenant.name')
                ->label('Tenant')
                ->sortable()
                ->searchable(),

            Tables\Columns\TextColumn::make('posted_at')
                ->label('Posted At')
                ->dateTime('M j, Y H:i')
                ->sortable(),

            Tables\Columns\TextColumn::make('invoice.invoice_id')
                ->label('Invoice ID')
                ->sortable(),

            Tables\Columns\TextColumn::make('payment.payment_id')
                ->label('Payment ID')
                ->sortable(),
        ];
    }

    protected function getTableFilters(): array
    {
        return [
            //
        ];
    }
}
