<?php

declare(strict_types=1);

namespace App\Filament\Resources\BeftnBatchResource\Pages;

use App\Filament\Resources\BeftnBatchResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditBeftnBatch extends EditRecord
{
    protected static string $resource = BeftnBatchResource::class;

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
