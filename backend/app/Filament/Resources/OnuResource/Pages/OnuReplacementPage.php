<?php

declare(strict_types=1);

namespace App\Filament\Resources\OnuResource\Pages;

use App\Filament\Resources\OnuResource;
use App\Models\Olt;
use App\Models\Onu;
use App\Services\Olt\OltManagerService;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class OnuReplacementPage extends EditRecord
{
    protected static string $resource = OnuResource::class;

    protected function getFormSchema(): array
    {
        return [
            Section::make('ONU Replacement')
                ->description('Replace a faulty ONU with a new device. The old ONU will be de-provisioned and the new one provisioned on the same PON port and index.')
                ->schema([
                    Grid::make(2)->schema([
                        Select::make('vendor')
                            ->label('Vendor')
                            ->options([
                                'bdcom' => 'BDCOM',
                                'cdata' => 'CDATA',
                                'huawei' => 'Huawei',
                                'vsol' => 'VSOL',
                                'zte' => 'ZTE',
                            ])
                            ->required()
                            ->disabled(),

                        TextInput::make('onu_id')
                            ->label('ONU ID')
                            ->required()
                            ->maxLength(64)
                            ->disabled(),

                        TextInput::make('serial_number')
                            ->label('Current Serial Number')
                            ->required()
                            ->maxLength(64)
                            ->disabled(),

                        TextInput::make('new_serial_number')
                            ->label('New Serial Number')
                            ->required()
                            ->maxLength(64)
                            ->helperText('Serial number of the replacement ONU'),

                        Select::make('pon_port')
                            ->label('PON Port')
                            ->required()
                            ->disabled(),

                        Select::make('onu_index')
                            ->label('ONU Index')
                            ->options([
                                1 => '1',
                                2 => '2',
                                3 => '3',
                                4 => '4',
                                5 => '5',
                                6 => '6',
                                7 => '7',
                                8 => '8',
                            ])
                            ->required()
                            ->disabled(),

                        Select::make('vlan_id')
                            ->label('VLAN ID')
                            ->required()
                            ->disabled(),

                        Select::make('status')
                            ->label('Status')
                            ->options([
                                'active' => 'Active',
                                'provisioning' => 'Provisioning',
                                'failed' => 'Failed',
                                'maintenance' => 'Maintenance',
                                'terminated' => 'Terminated',
                            ])
                            ->default('active')
                            ->required(),

                        TextInput::make('rx_power_dbm')
                            ->label('RX Power (dBm)')
                            ->numeric()
                            ->step(0.01)
                            ->nullable(),

                        TextInput::make('tx_power_dbm')
                            ->label('TX Power (dBm)')
                            ->numeric()
                            ->step(0.01)
                            ->nullable(),
                    ]),
                ]),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        // Pre-fill vendor from the OLT
        $record = $this->record;
        $olt = $record instanceof Onu ? $record->olt : null;
        if ($olt instanceof Olt) {
            $data['vendor'] = $olt->vendor;
        }

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Onu $onu */
        $onu = $record;
        $olt = $onu->olt;

        if (! $olt instanceof Olt) {
            Notification::make()
                ->title('Error')
                ->body('ONU is not associated with an OLT')
                ->danger()
                ->send();

            return $onu;
        }

        $manager = app(OltManagerService::class);

        // Step 1: De-provision the old ONU
        $deprovisionResult = $manager->deprovision($olt, $onu);

        if (! ($deprovisionResult['success'] ?? false)) {
            Notification::make()
                ->title('De-provisioning Failed')
                ->body("Failed to de-provision old ONU {$onu->serial_number}: ".($deprovisionResult['status'] ?? 'Unknown error'))
                ->warning()
                ->send();
        }

        // Step 2: Update the ONU record with new serial number
        $oldSerialNumber = $onu->serial_number;
        $onu->serial_number = $data['new_serial_number'];
        $onu->status = 'provisioning';
        $onu->save();

        // Step 3: Provision the new ONU
        $provisionResult = $manager->provision($olt, $onu);

        if ($provisionResult['success'] ?? false) {
            $onu->status = 'active';
            $onu->onu_index = $provisionResult['onu_index'] ?? $onu->onu_index;
            $onu->save();

            Notification::make()
                ->title('ONU Replaced Successfully')
                ->body("Replaced ONU {$oldSerialNumber} with {$onu->serial_number} on {$olt->name} (PON {$onu->pon_port}, Index {$onu->onu_index})")
                ->success()
                ->send();
        } else {
            $onu->status = 'failed';
            $onu->save();

            Notification::make()
                ->title('ONU Replacement Failed')
                ->body("Failed to provision replacement ONU {$onu->serial_number}: ".($provisionResult['status'] ?? 'Unknown error'))
                ->danger()
                ->send();
        }

        return $onu;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
