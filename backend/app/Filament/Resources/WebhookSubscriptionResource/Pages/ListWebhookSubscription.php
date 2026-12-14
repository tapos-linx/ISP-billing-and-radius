<?php

declare(strict_types=1);

namespace App\Filament\Resources\WebhookSubscriptionResource\Pages;

use App\Filament\Resources\WebhookSubscriptionResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListWebhookSubscription extends ListRecords
{
    protected static string $resource = WebhookSubscriptionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
