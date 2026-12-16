<?php

declare(strict_types=1);

namespace App\Filament\Resources\OnuResource\Pages;

use App\Filament\Resources\OnuResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewOnu extends ViewRecord
{
    protected static string $resource = OnuResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make(),
            Actions\DeleteAction::make(),
        ];
    }
}
