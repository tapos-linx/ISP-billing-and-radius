<?php

declare(strict_types=1);

namespace App\Filament\Resources\WebhookSubscriptionResource\Pages;

use App\Filament\Resources\WebhookSubscriptionResource;
use Filament\Resources\Pages\EditRecord;

class EditWebhookSubscription extends EditRecord
{
    protected static string $resource = WebhookSubscriptionResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
