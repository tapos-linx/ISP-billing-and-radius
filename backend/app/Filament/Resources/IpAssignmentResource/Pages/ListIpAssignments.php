<?php

declare(strict_types=1);

namespace App\Filament\Resources\IpAssignmentResource\Pages;

use App\Filament\Resources\IpAssignmentResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListIpAssignments extends ListRecords
{
    protected static string $resource = IpAssignmentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
