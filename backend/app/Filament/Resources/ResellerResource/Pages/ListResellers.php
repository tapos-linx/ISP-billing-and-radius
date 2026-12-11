<?php

declare(strict_types=1);

namespace App\Filament\Resources\ResellerResource\Pages;

use App\Filament\Resources\ResellerResource;
use App\Models\User;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListResellers extends ListRecords
{
    protected static string $resource = ResellerResource::class;

    protected function getQuery(): Builder
    {
        $query = User::query();

        if (method_exists($this->getResource(), 'getEloquentQuery')) {
            $query = $this->getResource()::getEloquentQuery()->getQuery();
        }

        return $query;
    }

    protected function getTableHeading(): string
    {
        return 'Resellers';
    }

    protected function getNoRecordsMessage(): string
    {
        return 'No resellers found.';
    }

    protected function getActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
