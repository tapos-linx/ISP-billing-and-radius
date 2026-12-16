<?php

declare(strict_types=1);

namespace App\Filament\Resources\AgentCommissionResource\Pages;

use App\Filament\Resources\AgentCommissionResource;
use Filament\Resources\Pages\CreateRecord;

class CreateAgentCommission extends CreateRecord
{
    protected static string $resource = AgentCommissionResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
