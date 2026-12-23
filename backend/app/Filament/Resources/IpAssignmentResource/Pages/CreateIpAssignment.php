<?php

declare(strict_types=1);

namespace App\Filament\Resources\IpAssignmentResource\Pages;

use App\Filament\Resources\IpAssignmentResource;
use Filament\Resources\Pages\CreateRecord;

class CreateIpAssignment extends CreateRecord
{
    protected static string $resource = IpAssignmentResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
