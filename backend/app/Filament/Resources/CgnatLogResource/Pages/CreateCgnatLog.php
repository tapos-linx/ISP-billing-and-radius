<?php

declare(strict_types=1);

namespace App\Filament\Resources\CgnatLogResource\Pages;

use App\Filament\Resources\CgnatLogResource;
use App\Models\CgnatBinding;
use App\Services\Tenant\TenantContext;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;

class CreateCgnatLog extends CreateRecord
{
    protected static string $resource = CgnatLogResource::class;

    protected function getFormSchema(): array
    {
        return [
            Section::make('CGNAT Binding Information')
                ->schema([
                    TextInput::make('tenant_id')
                        ->label('Tenant ID')
                        ->numeric()
                        ->default(fn (): int => app(TenantContext::class)->getTenantId() ?? 1)
                        ->disabled(),

                    TextInput::make('subscriber_id')
                        ->label('Subscriber ID')
                        ->required()
                        ->maxLength(36),

                    TextInput::make('private_ip')
                        ->label('Private IP')
                        ->maxLength(45),

                    TextInput::make('public_ip')
                        ->label('Public IP')
                        ->maxLength(45),

                    TextInput::make('port_start')
                        ->label('Port Start')
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(65535),

                    TextInput::make('port_end')
                        ->label('Port End')
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(65535),

                    DateTimePicker::make('allocated_at')
                        ->label('Allocated At')
                        ->native(false),
                ]),
        ];
    }

    protected function mutateCreatedRecord(CgnatBinding $record): void
    {
        $tenantId = app(TenantContext::class)->getTenantId()
            ?? (auth()->user()?->tenant_id !== null ? (int) auth()->user()->tenant_id : null)
            ?? (filament()->getTenant() !== null ? (int) filament()->getTenant()->getKey() : null);

        if ($tenantId === null || $tenantId <= 0) {
            abort(403, 'Tenant context is required.');
        }

        $record->tenant_id = $tenantId;

        // If subscriber_id is not provided, attempt to resolve from context or set null
        if (! filled($record->subscriber_id)) {
            // Subscriber will be assigned separately or via API
        }
    }

    protected function handleRecordCreated(CgnatBinding $record): void
    {
        Notification::make()
            ->title('CGNAT Binding Created')
            ->body("CGNAT binding created for {$record->private_ip} -> {$record->public_ip}")
            ->success()
            ->send();
    }
}
