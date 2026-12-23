<?php

declare(strict_types=1);

namespace App\Filament\Resources\FieldTechnicianResource\Pages;

use App\Filament\Resources\FieldTechnicianResource;
use App\Services\Rbac\RbacService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;

class CreateFieldTechnician extends CreateRecord
{
    protected static string $resource = FieldTechnicianResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['technician_id'] = (string) ($data['technician_id'] ?? Str::uuid());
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
