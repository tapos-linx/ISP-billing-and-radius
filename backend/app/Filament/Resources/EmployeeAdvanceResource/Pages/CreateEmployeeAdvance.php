<?php

declare(strict_types=1);

namespace App\Filament\Resources\EmployeeAdvanceResource\Pages;

use App\Filament\Resources\EmployeeAdvanceResource;
use Filament\Resources\Pages\CreateRecord;

class CreateEmployeeAdvance extends CreateRecord
{
    protected static string $resource = EmployeeAdvanceResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
