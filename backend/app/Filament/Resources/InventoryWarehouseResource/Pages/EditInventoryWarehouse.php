<?php

declare(strict_types=1);

namespace App\Filament\Resources\InventoryWarehouseResource\Pages;

use App\Filament\Resources\InventoryWarehouseResource;
use Filament\Resources\Pages\EditRecord;

class EditInventoryWarehouse extends EditRecord
{
    protected static string $resource = InventoryWarehouseResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
