<?php

namespace App\Filament\Resources\DistributionBoxResource\Pages;

use App\Filament\Resources\DistributionBoxResource;
use Filament\Pages\Page;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;

class ListDistributionBoxs extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string \$view = "filament.resources.distributionbox-resource.list";

    protected static ?string \$navigationIcon = "heroicon-o-list";
    protected static ?string \$navigationLabel = "DistributionBoxs";
    protected static ?string \$title = "DistributionBoxs";

    protected function getTableQuery()
    {
        return DistributionBox::query();
    }

    protected function getTableColumns(): array
    {
        return [
            // Define your columns here
        ];
    }
}
