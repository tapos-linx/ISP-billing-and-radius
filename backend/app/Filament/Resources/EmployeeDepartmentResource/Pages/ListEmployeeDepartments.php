<?php

namespace App\Filament\Resources\EmployeeDepartmentResource\Pages;

use App\Filament\Resources\EmployeeDepartmentResource;
use Filament\Pages\Page;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;

class ListEmployeeDepartments extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string \$view = "filament.resources.employeedepartment-resource.list";

    protected static ?string \$navigationIcon = "heroicon-o-list";
    protected static ?string \$navigationLabel = "EmployeeDepartments";
    protected static ?string \$title = "EmployeeDepartments";

    protected function getTableQuery()
    {
        return EmployeeDepartment::query();
    }

    protected function getTableColumns(): array
    {
        return [
            // Define your columns here
        ];
    }
}
