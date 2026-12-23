<?php

declare(strict_types=1);

namespace App\Filament\Resources\JournalEntryResource\Pages;

use App\Filament\Resources\JournalEntryResource;
use App\Models\JournalEntry;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListJournalEntries extends ListRecords
{
    protected static string $resource = JournalEntryResource::class;

    protected function getTableQuery(): Builder
    {
        return JournalEntry::query();
    }

    protected function getTableColumns(): array
    {
        return [
            //
        ];
    }

    protected function getTableFilters(): array
    {
        return [
            //
        ];
    }
}
