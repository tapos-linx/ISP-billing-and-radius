<?php

namespace App\Filament\Resources\SubzoneResource\Pages;

use App\Filament\Resources\SubzoneResource;
use Filament\Pages\Page;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;

class ListSubzones extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string \$view = "filament.resources.subzone-resource.list";

    protected static ?string \$navigationIcon = "heroicon-o-list";
    protected static ?string \$navigationLabel = "Subzones";
    protected static ?string \$title = "Subzones";

    protected function getTableQuery()
    {
        return Subzone::query();
    }

    protected function getTableColumns(): array
    {
        return [
            // Define your columns here
        ];
    }
}
