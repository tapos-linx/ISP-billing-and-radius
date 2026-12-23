<?php

declare(strict_types=1);

namespace App\Filament\Resources\FieldTechnicianResource\Pages;

use App\Filament\Resources\FieldTechnicianResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditFieldTechnician extends EditRecord
{
    protected static string $resource = FieldTechnicianResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
