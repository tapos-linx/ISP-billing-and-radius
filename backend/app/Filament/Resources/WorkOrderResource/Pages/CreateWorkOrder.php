<?php

declare(strict_types=1);

namespace App\Filament\Resources\WorkOrderResource\Pages;

use App\Filament\Resources\WorkOrderResource;
use App\Services\Rbac\RbacService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;

class CreateWorkOrder extends CreateRecord
{
    protected static string $resource = WorkOrderResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['order_id'] = (string) ($data['order_id'] ?? Str::uuid());
        $data['created_at'] = $data['created_at'] ?? now();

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
