<?php

declare(strict_types=1);

namespace App\Filament\Resources\OnuResource\Pages;

use App\Filament\Resources\OnuResource;
use Filament\Actions;
use Filament\Resources\Pages\CreateRecord;

class CreateOnu extends CreateRecord
{
    protected static string $resource = OnuResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}