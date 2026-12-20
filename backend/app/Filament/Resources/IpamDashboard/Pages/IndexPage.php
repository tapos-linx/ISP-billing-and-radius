<?php

declare(strict_types=1);

namespace App\Filament\Resources\IpamDashboard\Pages;

use App\Filament\Resources\IpamDashboard\IpamDashboard;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class IndexPage extends ListRecords
{
    protected static string $resource = IpamDashboard::class;

    protected static ?string $title = 'IP Address Management';

    protected static ?string $navigationIcon = 'heroicon-o-globe-alt';

    /**
     * Fail-closed access gate aligned with IpamDashboard.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function canAccess(array $parameters = []): bool
    {
        return IpamDashboard::canAccess();
    }

    /**
     * @var string IPv4 CIDR for subnet calculation
     */
    public string $ipv4Cidr = '10.0.0.0/24';

    /**
     * @var string IPv6 prefix for delegation
     */
    public string $ipv6Prefix = '2001:db8::/48';

    /**
     * @var array Calculation results from CIDR/IPv6 operations
     */
    public array $calcResult = [];

    /**
     * @var string IP address to check for conflicts
     */
    public string $conflictIp = '';

    /**
     * @var string New IP input for static allocation
     */
    public string $newIp = '';

    protected function formSchema(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('IPv4 Subnet Calculator')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('ipv4Cidr')
                                ->label('IPv4 CIDR')
                                ->default('10.0.0.0/24')
                                ->reactive()
                                ->live(onBlur: true)
                                ->afterStateUpdated(function (?string $state, callable $set): void {
                                    if ($state) {
                                        $set('calcResult', ipam_cidr_calc($state));
                                    }
                                }),

                            Select::make('newIp')
                                ->label('Static IP')
                                ->options(
                                    fn (string $state): array => $state
                                        ? ipam_get_available_ips($state)
                                        : []
                                )
                                ->placeholder('Select from available'),
                        ]),
                    ]),

                Section::make('IPv6 Delegated Prefix Allocation')
                    ->schema([
                        TextInput::make('ipv6Prefix')
                            ->label('IPv6 Prefix')
                            ->default('2001:db8::/48')
                            ->reactive()
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (?string $state, callable $set): void {
                                if ($state) {
                                    $set('calcResult', ipam_allocate_ipv6($state));
                                }
                            }),
                    ]),

                Section::make('Conflict Detection')
                    ->schema([
                        TextInput::make('conflictIp')
                            ->label('IP to Check')
                            ->reactive()
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (?string $state, callable $set): void {
                                if ($state) {
                                    $conflict = ipam_check_conflict($state);
                                    $notification = Notification::make()
                                        ->title($conflict['has_conflict'] ? 'Conflict Detected' : 'No Conflict')
                                        ->body($conflict['message'])
                                        ->color($conflict['has_conflict'] ? 'danger' : 'success');
                                    $notification->send();
                                    $set('calcResult', array_merge($this->calcResult, $conflict));
                                }
                            }),
                    ]),

                Section::make('CIDR Calculation Results')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('calcResult.first_usable')
                                ->label('First Usable IP')
                                ->numeric()
                                ->readonly(),

                            TextInput::make('calcResult.last_usable')
                                ->label('Last Usable IP')
                                ->numeric()
                                ->readonly(),

                            TextInput::make('calcResult.total_ips')
                                ->label('Total IPs')
                                ->numeric()
                                ->readonly(),

                            TextInput::make('calcResult.network')
                                ->label('Network IP')
                                ->numeric()
                                ->readonly(),
                        ]),
                    ]),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('pool_name')
                    ->label('Pool Name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('subnet_cidr')
                    ->label('Subnet CIDR')
                    ->sortable(),

                TextColumn::make('allocated_ips')
                    ->label('Allocated')
                    ->sortable(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'active',
                        'danger' => 'inactive',
                    ]),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public function getRelations(): array
    {
        return [];
    }
}
