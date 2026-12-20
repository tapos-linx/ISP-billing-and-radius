<?php

declare(strict_types=1);

namespace App\Filament\Resources\BeftnBatchResource\Pages;

use App\Filament\Resources\BeftnBatchResource;
use App\Services\Rbac\RbacService;
use Filament\Resources\Pages\CreateRecord;

class CreateBeftnBatch extends CreateRecord
{
    protected static string $resource = BeftnBatchResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = auth()->user();
        if ($user !== null && app(RbacService::class)->normalizeRole($user->role) !== RbacService::ROLE_SUPER_ADMIN) {
            $data['tenant_id'] = (int) $user->tenant_id;
        } elseif (! isset($data['tenant_id'])) {
            $tenant = filament()->getTenant();
            if ($tenant !== null) {
                $data['tenant_id'] = (int) $tenant->getKey();
            }
        }

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
