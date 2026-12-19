<?php

declare(strict_types=1);

namespace App\Filament\Resources\IpPoolResource\Pages;

use App\Filament\Resources\IpPoolResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListIpPools extends ListRecords
{
    protected static string $resource = IpPoolResource::class;

    protected ?string $heading = 'IP Pools';

    protected ?string $subtitle = 'Manage IP address pools';

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label('Create Pool')
                ->url(fn (): string => IpPoolResource::getUrl('create')),
        ];
    }
}
