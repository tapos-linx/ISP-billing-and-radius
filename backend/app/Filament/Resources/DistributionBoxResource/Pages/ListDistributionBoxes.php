<?php

declare(strict_types=1);

namespace App\Filament\Resources\DistributionBoxResource\Pages;

use App\Filament\Resources\DistributionBoxResource;
use Filament\Resources\Pages\ListRecords;

class ListDistributionBoxes extends ListRecords
{
    protected static string $resource = DistributionBoxResource::class;
}
