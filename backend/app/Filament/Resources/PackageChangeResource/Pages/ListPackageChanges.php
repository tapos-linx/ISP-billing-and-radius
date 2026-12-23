<?php

declare(strict_types=1);

namespace App\Filament\Resources\PackageChangeResource\Pages;

use App\Filament\Resources\PackageChangeResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListPackageChanges extends ListRecords
{
    protected static string $resource = PackageChangeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
