<?php

declare(strict_types=1);

namespace App\Filament\Resources\SubzoneResource\Pages;

use App\Filament\Resources\SubzoneResource;
use Filament\Resources\Pages\ListRecords;

class ListSubzones extends ListRecords
{
    protected static string $resource = SubzoneResource::class;
}
