<?php

declare(strict_types=1);

namespace App\Filament\Resources\CgnatLogResource\Pages;

use App\Filament\Resources\CgnatLogResource;
use App\Models\CgnatBinding;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListCgnatLogs extends ListRecords
{
    protected static string $resource = CgnatLogResource::class;

    protected function getQuery(): Builder
    {
        $query = CgnatBinding::query();

        if (method_exists($this->getResource(), 'getEloquentQuery')) {
            $query = $this->getResource()::getEloquentQuery()->getQuery();
        }

        return $query;
    }

    protected function getTableHeading(): string
    {
        return 'CGNAT Logs';
    }

    protected function getNoRecordsMessage(): string
    {
        return 'No CGNAT logs found.';
    }

    protected function getActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
