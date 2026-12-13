<?php

declare(strict_types=1);

namespace App\Filament\Resources\VoucherResource\Pages;

use App\Filament\Resources\VoucherResource;
use App\Models\HotspotVoucher;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;

class CreateVoucher extends CreateRecord
{
    protected static string $resource = VoucherResource::class;

    protected function getFormSchema(): array
    {
        return [
            Section::make('Voucher Information')
                ->schema([
                    Grid::make(2)->schema([
                        TextInput::make('code')
                            ->label('Voucher Code')
                            ->required()
                            ->maxLength(64)
                            ->unique(ignoreRecord: true)
                            ->placeholder('e.g., WIFI-ABCD-EFGH'),

                        TextInput::make('pin')
                            ->label('PIN Code')
                            ->required()
                            ->maxLength(4)
                            ->placeholder('0000'),

                        Select::make('status')
                            ->label('Status')
                            ->options([
                                'generated' => 'Generated',
                                'active' => 'Active',
                            ])
                            ->default('generated')
                            ->required(),

                        Select::make('profile_id')
                            ->label('Profile')
                            ->relationship('profile', 'name')
                            ->searchable()
                            ->preload()
                            ->required(),

                        TextInput::make('price_bdt')
                            ->label('Price (BDT)')
                            ->numeric()
                            ->step(0.01)
                            ->default(0.00),

                        DateTimePicker::make('expires_at')
                            ->label('Expires At')
                            ->native(false),

                        TextInput::make('mac_address')
                            ->label('MAC Address')
                            ->maxLength(17)
                            ->placeholder('AA:BB:CC:DD:EE:FF'),

                        TextInput::make('rate_limit_down_kbps')
                            ->label('Download Rate (kbps)')
                            ->numeric()
                            ->default(512),

                        TextInput::make('rate_limit_up_kbps')
                            ->label('Upload Rate (kbps)')
                            ->numeric()
                            ->default(256),
                    ]),
                ]),
        ];
    }

    protected function mutateCreatedRecord(HotspotVoucher $record): void
    {
        // Tenant ID is auto-resolved by the BelongsToTenant concern on the model
    }

    protected function handleRecordCreated(HotspotVoucher $record): void
    {
        Notification::make()
            ->title('Voucher Created')
            ->body("Voucher {$record->code} created.")
            ->success()
            ->send();
    }
}
