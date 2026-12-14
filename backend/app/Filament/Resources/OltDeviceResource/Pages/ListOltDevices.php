<?php

declare(strict_types=1);

namespace App\Filament\Resources\OltDeviceResource\Pages;

use App\Filament\Resources\OltDeviceResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListOltDevices extends ListRecords
{
    protected static string $resource = OltDeviceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
