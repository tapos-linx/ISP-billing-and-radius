<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\WorkOrderResource\Pages;
use App\Models\FieldTechnician;
use App\Models\Subscriber;
use App\Models\Ticket;
use App\Models\WorkOrder;
use App\Services\FieldOps\FieldWorkforceService;
use App\Services\Rbac\RbacService;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Part 5 P0 #8: Field Workforce Work Order Management Resource.
 *
 * Manages tenant-scoped dispatch work orders backed by WorkOrder / FieldTechnician
 * and FieldWorkforceService lifecycle transitions.
 */
class WorkOrderResource extends Resource
{
    protected static ?string $model = WorkOrder::class;

    protected static ?string $navigationIcon = 'heroicon-o-wrench-screwdriver';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'order_number';

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', WorkOrder::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', WorkOrder::class);
    }

    public static function canEdit(Model $record): bool
    {
        return Gate::allows('update', $record);
    }

    public static function canDelete(Model $record): bool
    {
        return Gate::allows('delete', $record);
    }

    public static function canDeleteAny(): bool
    {
        return Gate::allows('deleteAny', WorkOrder::class);
    }

    /**
     * @return Builder<WorkOrder>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<WorkOrder> $query */
        $query = parent::getEloquentQuery();
        $user = auth()->user();

        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }

        if (app(RbacService::class)->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return $query;
        }

        if ($user->tenant_id === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('tenant_id', (int) $user->tenant_id);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Work Order Details')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('order_number')
                                ->label('Order Number')
                                ->required()
                                ->maxLength(64)
                                ->default(fn (): string => 'WO-'.strtoupper(Str::random(8))),

                            Select::make('type')
                                ->label('Work Type')
                                ->required()
                                ->default('repair')
                                ->options([
                                    'install' => 'Installation',
                                    'repair' => 'Repair / Fault',
                                    'upgrade' => 'Upgrade',
                                    'disconnect' => 'Disconnection',
                                    'maintenance' => 'Maintenance',
                                ]),

                            Select::make('priority')
                                ->label('Priority')
                                ->required()
                                ->default('medium')
                                ->options([
                                    'low' => 'Low',
                                    'medium' => 'Medium',
                                    'high' => 'High',
                                    'critical' => 'Critical',
                                ]),

                            Select::make('status')
                                ->label('Status')
                                ->required()
                                ->default('pending')
                                ->options([
                                    'pending' => 'Pending',
                                    'assigned' => 'Assigned',
                                    'in_progress' => 'In Progress',
                                    'completed' => 'Completed',
                                    'cancelled' => 'Cancelled',
                                ]),

                            Select::make('technician_id')
                                ->label('Assigned Technician')
                                ->searchable()
                                ->preload()
                                ->nullable()
                                ->options(fn (): array => self::tenantTechnicianOptions()),

                            Select::make('subscriber_id')
                                ->label('Subscriber')
                                ->searchable()
                                ->nullable()
                                ->options(fn (): array => self::tenantSubscriberOptions()),

                            Select::make('ticket_id')
                                ->label('Linked Ticket')
                                ->searchable()
                                ->nullable()
                                ->options(fn (): array => self::tenantTicketOptions()),

                            DateTimePicker::make('scheduled_at')
                                ->label('Scheduled At')
                                ->default(now()),
                        ]),

                        TextInput::make('address')
                            ->label('Service Address')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),

                        Grid::make(2)->schema([
                            TextInput::make('lat')
                                ->label('Latitude')
                                ->numeric()
                                ->nullable(),
                            TextInput::make('lng')
                                ->label('Longitude')
                                ->numeric()
                                ->nullable(),
                        ]),

                        Textarea::make('notes')
                            ->label('Dispatch / Resolution Notes')
                            ->rows(3)
                            ->columnSpanFull(),

                        TextInput::make('customer_signature')
                            ->label('Customer Signature')
                            ->maxLength(255)
                            ->nullable(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('order_number')
                    ->label('Order #')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('type')
                    ->label('Type')
                    ->badge()
                    ->sortable(),

                TextColumn::make('priority')
                    ->label('Priority')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'critical' => 'danger',
                        'high' => 'warning',
                        'medium' => 'info',
                        default => 'gray',
                    })
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'completed' => 'success',
                        'in_progress' => 'warning',
                        'assigned' => 'info',
                        'cancelled' => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),

                TextColumn::make('technician.name')
                    ->label('Technician')
                    ->placeholder('Unassigned')
                    ->searchable(),

                TextColumn::make('address')
                    ->label('Address')
                    ->limit(36)
                    ->toggleable(),

                TextColumn::make('scheduled_at')
                    ->label('Scheduled')
                    ->dateTime('M j, Y H:i')
                    ->sortable(),

                TextColumn::make('completed_at')
                    ->label('Completed')
                    ->dateTime('M j, Y H:i')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'pending' => 'Pending',
                        'assigned' => 'Assigned',
                        'in_progress' => 'In Progress',
                        'completed' => 'Completed',
                        'cancelled' => 'Cancelled',
                    ]),
                SelectFilter::make('priority')
                    ->options([
                        'low' => 'Low',
                        'medium' => 'Medium',
                        'high' => 'High',
                        'critical' => 'Critical',
                    ]),
                SelectFilter::make('technician_id')
                    ->label('Technician')
                    ->options(fn (): array => self::tenantTechnicianOptions()),
            ])
            ->actions([
                Action::make('assign')
                    ->label('Assign')
                    ->icon('heroicon-o-user-plus')
                    ->color('info')
                    ->visible(fn (WorkOrder $record): bool => $record->status === 'pending' && Gate::allows('update', $record))
                    ->form([
                        Select::make('technician_id')
                            ->label('Technician')
                            ->required()
                            ->options(fn (WorkOrder $record): array => self::tenantTechnicianOptions((int) $record->tenant_id)),
                    ])
                    ->action(function (WorkOrder $record, array $data): void {
                        $technicianId = (string) ($data['technician_id'] ?? '');
                        $tech = FieldTechnician::withoutGlobalScopes()
                            ->where('technician_id', $technicianId)
                            ->where('tenant_id', (int) $record->tenant_id)
                            ->first();

                        if ($tech === null) {
                            Notification::make()
                                ->title('Technician not found in tenant')
                                ->danger()
                                ->send();

                            return;
                        }

                        app(FieldWorkforceService::class)->assignWorkOrder((string) $record->order_id, (string) $tech->technician_id);
                        Notification::make()->title("Assigned to {$tech->name}")->success()->send();
                    }),

                Action::make('start')
                    ->label('Start')
                    ->icon('heroicon-o-play')
                    ->color('warning')
                    ->visible(fn (WorkOrder $record): bool => $record->status === 'assigned' && Gate::allows('update', $record))
                    ->action(function (WorkOrder $record): void {
                        $record->update(['status' => 'in_progress']);
                        Notification::make()->title('Work order started')->success()->send();
                    }),

                Action::make('complete')
                    ->label('Complete')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (WorkOrder $record): bool => in_array($record->status, ['assigned', 'in_progress'], true) && Gate::allows('update', $record))
                    ->form([
                        TextInput::make('customer_signature')
                            ->label('Customer Signature')
                            ->required()
                            ->maxLength(255),
                        Textarea::make('notes')
                            ->label('Completion Notes')
                            ->rows(2)
                            ->nullable(),
                    ])
                    ->action(function (WorkOrder $record, array $data): void {
                        app(FieldWorkforceService::class)->completeWorkOrder(
                            (string) $record->order_id,
                            (string) ($data['customer_signature'] ?? ''),
                            isset($data['notes']) && $data['notes'] !== '' ? (string) $data['notes'] : null,
                        );
                        Notification::make()->title('Work order completed')->success()->send();
                    }),

                Action::make('cancel')
                    ->label('Cancel')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (WorkOrder $record): bool => in_array($record->status, ['pending', 'assigned', 'in_progress'], true) && Gate::allows('update', $record))
                    ->action(function (WorkOrder $record): void {
                        $record->update(['status' => 'cancelled']);
                        Notification::make()->title('Work order cancelled')->warning()->send();
                    }),

                EditAction::make(),
            ])
            ->defaultSort('scheduled_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListWorkOrders::route('/'),
            'create' => Pages\CreateWorkOrder::route('/create'),
            'edit' => Pages\EditWorkOrder::route('/{record}/edit'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function tenantTechnicianOptions(?int $explicitTenantId = null): array
    {
        $query = FieldTechnician::query()->orderBy('name');

        if ($explicitTenantId !== null) {
            $query->where('tenant_id', $explicitTenantId);
        } elseif (($user = auth()->user()) !== null && app(RbacService::class)->normalizeRole($user->role) !== RbacService::ROLE_SUPER_ADMIN) {
            if ($user->tenant_id === null) {
                return [];
            }
            $query->where('tenant_id', (int) $user->tenant_id);
        }

        /** @var array<string, string> $options */
        $options = $query->pluck('name', 'technician_id')->all();

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private static function tenantSubscriberOptions(): array
    {
        $query = Subscriber::query()->orderBy('username')->limit(200);
        $user = auth()->user();

        if ($user !== null && app(RbacService::class)->normalizeRole($user->role) !== RbacService::ROLE_SUPER_ADMIN) {
            if ($user->tenant_id === null) {
                return [];
            }
            $query->where('tenant_id', (int) $user->tenant_id);
        }

        /** @var array<string, string> $options */
        $options = $query->pluck('username', 'subscriber_id')->all();

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private static function tenantTicketOptions(): array
    {
        $query = Ticket::query()->orderBy('ticket_number')->limit(200);
        $user = auth()->user();

        if ($user !== null && app(RbacService::class)->normalizeRole($user->role) !== RbacService::ROLE_SUPER_ADMIN) {
            if ($user->tenant_id === null) {
                return [];
            }
            $query->where('tenant_id', (int) $user->tenant_id);
        }

        /** @var array<string, string> $options */
        $options = $query->pluck('ticket_number', 'ticket_id')->all();

        return $options;
    }
}
