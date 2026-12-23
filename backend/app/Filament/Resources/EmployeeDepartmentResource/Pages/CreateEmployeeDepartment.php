<?php

declare(strict_types=1);

namespace App\Filament\Resources\EmployeeDepartmentResource\Pages;

use App\Filament\Resources\EmployeeDepartmentResource;
use Filament\Resources\Pages\CreateRecord;

class CreateEmployeeDepartment extends CreateRecord
{
    protected static string $resource = EmployeeDepartmentResource::class;
}
