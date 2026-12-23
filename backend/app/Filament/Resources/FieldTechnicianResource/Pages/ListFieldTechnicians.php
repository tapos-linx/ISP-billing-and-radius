<?php

declare(strict_types=1);

namespace App\Filament\Resources\FieldTechnicianResource\Pages;

use App\Filament\Resources\FieldTechnicianResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListFieldTechnicians extends ListRecords
{
    protected static string $resource = FieldTechnicianResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
