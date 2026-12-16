<?php

namespace App\Filament\Resources\ZoneResource\Pages;

use App\Filament\Resources\ZoneResource;
use Filament\Pages\Page;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;

class ListZones extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string \$view = "filament.resources.zone-resource.list";

    protected static ?string \$navigationIcon = "heroicon-o-list";
    protected static ?string \$navigationLabel = "Zones";
    protected static ?string \$title = "Zones";

    protected function getTableQuery()
    {
        return Zone::query();
    }

    protected function getTableColumns(): array
    {
        return [
            // Define your columns here
        ];
    }
}
