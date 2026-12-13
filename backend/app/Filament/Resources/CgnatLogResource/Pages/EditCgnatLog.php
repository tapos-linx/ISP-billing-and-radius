<?php

declare(strict_types=1);

namespace App\Filament\Resources\CgnatLogResource\Pages;

use App\Filament\Resources\CgnatLogResource;
use App\Models\CgnatBinding;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Livewire\Component;

class EditCgnatLog extends EditRecord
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

                    DateTimePicker::make('released_at')
                        ->label('Released At')
                        ->native(false),
                ]),
        ];
    }

    protected function handleRecordUpdated(CgnatBinding $record, Component $livewire): void
    {
        Notification::make()
            ->title('CGNAT Binding Updated')
            ->body("CGNAT binding updated for {$record->private_ip} -> {$record->public_ip}")
            ->success()
            ->send();
    }
}
