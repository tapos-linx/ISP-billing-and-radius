<?php

declare(strict_types=1);

namespace App\Filament\Resources\EmployeeDepartmentResource\Pages;

use App\Filament\Resources\EmployeeDepartmentResource;
use Filament\Resources\Pages\EditRecord;

class EditEmployeeDepartment extends EditRecord
{
    protected static string $resource = EmployeeDepartmentResource::class;
}
