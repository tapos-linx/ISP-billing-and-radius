<?php

declare(strict_types=1);

namespace App\Filament\Resources\WholesaleCarrierResource\Pages;

use App\Filament\Resources\WholesaleCarrierResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListWholesaleCarriers extends ListRecords
{
    protected static string $resource = WholesaleCarrierResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
