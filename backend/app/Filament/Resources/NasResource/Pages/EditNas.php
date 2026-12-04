<?php

declare(strict_types=1);

namespace App\Filament\Resources\NasResource\Pages;

use App\Filament\Resources\NasResource;
use Filament\Resources\Pages\EditRecord;

class EditNas extends EditRecord
{
    protected static string $resource = NasResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
