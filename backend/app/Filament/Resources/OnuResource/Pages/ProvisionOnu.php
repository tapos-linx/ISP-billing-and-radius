<?php

declare(strict_types=1);

namespace App\Filament\Resources\OnuResource\Pages;

use App\Filament\Resources\OnuResource;
use App\Models\Olt;
use App\Models\Onu;
use App\Services\Olt\OltManagerService;
use Filament\Actions;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;

class ProvisionOnu extends CreateRecord
{
    protected static string $resource = OnuResource::class;

    protected function getFormSchema(): array
    {
        return [
            Section::make('Provision ONU')
                ->schema([
                    Grid::make(2)->schema([
                        Select::make('olt_id')
                            ->label('OLT')
                            ->options(Olt::query()->pluck('name', 'olt_id')->toArray())
                            ->required()
                            ->searchable()
                            ->reactive()
                            ->afterStateUpdated(fn (callable $set) => $set('vendor', '')),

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
                            ->default(fn () => 'ONU-' . Str::upper(Str::random(8))),

                        TextInput::make('serial_number')
                            ->label('Serial Number')
                            ->required()
                            ->maxLength(64),

                        Select::make('pon_port')
                            ->label('PON Port')
                            ->numeric()
                            ->required()
                            ->minValue(1)
                            ->maxValue(16),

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
                            ->required(),

                        Select::make('vlan_id')
                            ->label('VLAN ID')
                            ->options([
                                10 => '10',
                                20 => '20',
                                30 => '30',
                                40 => '40',
                                50 => '50',
                                100 => '100',
                                200 => '200',
                                300 => '300',
                            ])
                            ->required(),

                        Select::make('status')
                            ->label('Status')
                            ->options([
                                'provisioning' => 'Provisioning',
                                'active' => 'Active',
                                'failed' => 'Failed',
                                'maintenance' => 'Maintenance',
                                'terminated' => 'Terminated',
                            ])
                            ->default('provisioning')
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

    protected function mutateCreateData(array $data): array
    {
        // Set default values for provisioning
        $data['status'] = 'provisioning';
        $data['tenant_id'] = auth()->user()?->tenant_id ?? 1;

        // Auto-fill vendor from selected OLT
        if (empty($data['vendor']) && !empty($data['olt_id'])) {
            $olt = Olt::find($data['olt_id']);
            if ($olt) {
                $data['vendor'] = $olt->vendor;
            }
        }

        return $data;
    }

    protected function handleRecordCreation(array $data): \Illuminate\Database\Eloquent\Model
    {
        // Create the ONU record first
        $onu = Onu::create([
            'onu_id' => $data['onu_id'],
            'olt_id' => $data['olt_id'],
            'tenant_id' => $data['tenant_id'],
            'serial_number' => $data['serial_number'],
            'pon_port' => $data['pon_port'],
            'onu_index' => $data['onu_index'],
            'vlan_id' => $data['vlan_id'],
            'vendor' => $data['vendor'],
            'status' => 'provisioning',
            'rx_power_dbm' => $data['rx_power_dbm'] ?? null,
            'tx_power_dbm' => $data['tx_power_dbm'] ?? null,
        ]);

        // Provision via OltManagerService (dry-run mode by default)
        $olt = Olt::find($data['olt_id']);
        if ($olt) {
            $manager = app(OltManagerService::class);
            $result = $manager->provision($olt, $onu);

            if ($result['success'] ?? false) {
                $onu->status = 'provisioned';
                $onu->onu_index = $result['onu_index'] ?? $data['onu_index'];
                $onu->save();

                Notification::make()
                    ->title('ONU Provisioned Successfully')
                    ->body("ONU {$onu->serial_number} provisioned on {$olt->name} (PON {$onu->pon_port}, Index {$onu->onu_index})")
                    ->success()
                    ->send();
            } else {
                $onu->status = 'failed';
                $onu->save();

                Notification::make()
                    ->title('ONU Provisioning Failed')
                    ->body("Failed to provision ONU {$onu->serial_number}: " . ($result['status'] ?? 'Unknown error'))
                    ->danger()
                    ->send();
            }
        }

        return $onu;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}