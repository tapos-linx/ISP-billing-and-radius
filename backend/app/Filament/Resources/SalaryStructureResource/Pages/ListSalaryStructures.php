<?php

namespace App\Filament\Resources\SalaryStructureResource\Pages;

use App\Filament\Resources\SalaryStructureResource;
use Filament\Pages\Page;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;

class ListSalaryStructures extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string \$view = "filament.resources.salarystructure-resource.list";

    protected static ?string \$navigationIcon = "heroicon-o-list";
    protected static ?string \$navigationLabel = "SalaryStructures";
    protected static ?string \$title = "SalaryStructures";

    protected function getTableQuery()
    {
        return SalaryStructure::query();
    }

    protected function getTableColumns(): array
    {
        return [
            // Define your columns here
        ];
    }
}
