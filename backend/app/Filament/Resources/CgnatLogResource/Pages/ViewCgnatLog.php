<?php

declare(strict_types=1);

namespace App\Filament\Resources\CgnatLogResource\Pages;

use App\Filament\Resources\CgnatLogResource;
use Filament\Resources\Pages\ViewRecord;

class ViewCgnatLog extends ViewRecord
{
    protected static string $resource = CgnatLogResource::class;

    protected function getTableHeading(): string
    {
        return 'CGNAT Binding Details';
    }

    protected function getNoRecordsMessage(): string
    {
        return 'No CGNAT binding found.';
    }

    protected function getActions(): array
    {
        return [];
    }
}
