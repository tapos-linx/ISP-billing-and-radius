<?php

declare(strict_types=1);

namespace App\Filament\Resources\BeftnBatchResource\Pages;

use App\Filament\Resources\BeftnBatchResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListBeftnBatches extends ListRecords
{
    protected static string $resource = BeftnBatchResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
