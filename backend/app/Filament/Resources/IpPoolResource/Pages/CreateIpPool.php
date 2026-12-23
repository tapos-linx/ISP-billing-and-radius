<?php

declare(strict_types=1);

namespace App\Filament\Resources\IpPoolResource\Pages;

use App\Filament\Resources\IpPoolResource;
use Filament\Resources\Pages\CreateRecord;

class CreateIpPool extends CreateRecord
{
    protected static string $resource = IpPoolResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
