<?php

declare(strict_types=1);

namespace App\Filament\Resources\WebhookSubscriptionResource\Pages;

use App\Filament\Resources\WebhookSubscriptionResource;
use Filament\Resources\Pages\CreateRecord;

class CreateWebhookSubscription extends CreateRecord
{
    protected static string $resource = WebhookSubscriptionResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
