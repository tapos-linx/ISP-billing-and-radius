<?php

declare(strict_types=1);

namespace App\Filament\Resources\EmployeeDepartmentResource\Pages;

use App\Filament\Resources\EmployeeDepartmentResource;
use Filament\Resources\Pages\ListRecords;

class ListEmployeeDepartments extends ListRecords
{
    protected static string $resource = EmployeeDepartmentResource::class;
}
