<?php

declare(strict_types=1);

namespace App\Filament\Resources\OltDeviceResource\Pages;

use App\Filament\Resources\OltDeviceResource;
use Filament\Forms\Form;
use Filament\Resources\Pages\CreateRecord;

class CreateOltDevice extends CreateRecord
{
    protected static string $resource = OltDeviceResource::class;
}