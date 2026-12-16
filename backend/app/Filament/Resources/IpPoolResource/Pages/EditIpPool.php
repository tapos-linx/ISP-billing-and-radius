<?php

declare(strict_types=1);

namespace App\Filament\Resources\IpPoolResource\Pages;

use App\Filament\Resources\IpPoolResource;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\EditRecord;

class EditIpPool extends EditRecord
{
    protected static string $resource = IpPoolResource::class;

    protected ?string $heading = 'Edit IP Pool';

    protected ?string $subtitle = 'Update IP pool details';

    protected function getFormSchema(): array
    {
        return [
            Section::make('IP Pool Configuration')
                ->schema([
                    Grid::make(2)->schema([
                        TextInput::make('pool_name')
                            ->label('Pool Name')
                            ->required()
                            ->maxLength(128),

                        TextInput::make('subnet_cidr')
                            ->label('Subnet CIDR')
                            ->required()
                            ->reactive()
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (?string $state, callable $set): void {
                                if ($state) {
                                    $calc = ipam_cidr_calc($state);
                                    $set('range_start', $calc['network']['first_usable'] ?? '');
                                    $set('range_end', $calc['network']['last_usable'] ?? '');
                                    $set('gateway_ip', $calc['gateway'] ?? '');
                                    $set('total_ips', $calc['total_ips'] ?? 0);
                                }
                            }),

                        TextInput::make('range_start')
                            ->label('Range Start')
                            ->numeric()
                            ->default('10.0.0.1'),

                        TextInput::make('range_end')
                            ->label('Range End')
                            ->numeric()
                            ->default('10.0.0.254'),

                        TextInput::make('gateway_ip')
                            ->label('Gateway IP')
                            ->numeric()
                            ->default('10.0.0.1'),

                        TextInput::make('total_ips')
                            ->label('Total IPs')
                            ->numeric()
                            ->readonly(),

                        Select::make('status')
                            ->label('Status')
                            ->options([
                                'active' => 'Active',
                                'inactive' => 'Inactive',
                            ])
                            ->default('active'),
                    ]),
                ]),

            Section::make('Pool Statistics')
                ->schema([
                    Grid::make(2)->schema([
                        TextInput::make('allocated_ips')
                            ->label('Allocated IPs')
                            ->numeric()
                            ->readonly(),

                        TextInput::make('utilization')
                            ->label('Utilization %')
                            ->numeric()
                            ->readonly()
                            ->default(0),
                    ]),
                ]),
        ];
    }
}
