<?php

declare(strict_types=1);

namespace App\Filament\Resources\WholesaleCarrierResource\Pages;

use App\Filament\Resources\WholesaleCarrierResource;
use Filament\Resources\Pages\EditRecord;

class EditWholesaleCarrier extends EditRecord
{
    protected static string $resource = WholesaleCarrierResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
