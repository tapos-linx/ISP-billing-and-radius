<?php

namespace App\Filament\Resources\BranchResource\Pages;

use App\Filament\Resources\BranchResource;
use Filament\Pages\Page;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;

class ListBranchs extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string \$view = "filament.resources.branch-resource.list";

    protected static ?string \$navigationIcon = "heroicon-o-list";
    protected static ?string \$navigationLabel = "Branchs";
    protected static ?string \$title = "Branchs";

    protected function getTableQuery()
    {
        return Branch::query();
    }

    protected function getTableColumns(): array
    {
        return [
            // Define your columns here
        ];
    }
}
