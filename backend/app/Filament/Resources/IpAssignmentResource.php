<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\IpAssignmentResource\Pages;
use App\Models\IpAssignmentHistory;
use App\Models\Tenant;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\BulkActionGroup;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\DeleteBulkAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class IpAssignmentResource extends Resource
{
    protected static ?string $model = IpAssignmentHistory::class;

    protected static ?string $navigationIcon = 'heroicon-o-assign';

    protected static ?string $navigationGroup = 'Network & IPAM';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', IpAssignmentHistory::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', IpAssignmentHistory::class);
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
        return Gate::allows('deleteAny', IpAssignmentHistory::class);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Assignment Details')
                    ->schema([
                        Select::make('subscriber_id')
                            ->label('Subscriber')
                            ->relationship('subscriber', 'username')
                            ->searchable()
                            ->preload()
                            ->required(),

                        Select::make('tenant_id')
                            ->label('Tenant')
                            ->options(
                                fn () => Tenant::query()
                                    ->orderBy('name')
                                    ->pluck('name', 'id')
                            )
                            ->searchable()
                            ->preload(),

                        TextInput::make('framed_ip')
                            ->label('Assigned IP')
                            ->required(),

                        TextInput::make('delegated_ipv6_prefix')
                            ->label('IPv6 Delegated Prefix')
                            ->placeholder('Auto-assigned'),

                        TextInput::make('nas_ip')
                            ->label('NAS IP')
                            ->placeholder('NAS IP address'),

                        TextInput::make('mac_address')
                            ->label('MAC Address')
                            ->placeholder('MAC address'),

                        TextInput::make('session_id')
                            ->label('Session ID')
                            ->placeholder('PPPoE session ID'),

                        Select::make('status')
                            ->label('Status')
                            ->options([
                                'allocated' => 'Allocated',
                                'released' => 'Released',
                                'reserved' => 'Reserved',
                            ])
                            ->default('allocated'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('subscriber.username')
                    ->label('Subscriber')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('framed_ip')
                    ->label('IP Address')
                    ->sortable(),

                TextColumn::make('delegated_ipv6_prefix')
                    ->label('IPv6 Prefix')
                    ->sortable(),

                TextColumn::make('nas_ip')
                    ->label('NAS IP')
                    ->sortable(),

                TextColumn::make('mac_address')
                    ->label('MAC Address')
                    ->sortable(),

                TextColumn::make('session_id')
                    ->label('Session ID')
                    ->sortable(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'allocated',
                        'warning' => 'reserved',
                        'danger' => 'released',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'allocated' => '🟢 Allocated',
                        'reserved' => '🟡 Reserved',
                        'released' => '🔴 Released',
                        default => $state,
                    }),

                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->sortable()
                    ->searchable(),

                TextColumn::make('assigned_at')
                    ->label('Assigned At')
                    ->dateTime('M j, Y H:i')
                    ->sortable(),

                TextColumn::make('released_at')
                    ->label('Released At')
                    ->dateTime('M j, Y H:i')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'allocated' => 'Allocated',
                        'reserved' => 'Reserved',
                        'released' => 'Released',
                    ]),
                Tables\Filters\SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->relationship('tenant', 'name'),
            ])
            ->actions([
                Action::make('release')
                    ->label('Release')
                    ->icon('heroicon-o-arrow-path')
                    ->color('danger')
                    ->action(function (IpAssignmentHistory $record): void {
                        $subscriberName = $record->subscriber?->username ?? 'unknown';
                        Notification::make()
                            ->title('Release IP')
                            ->icon('heroicon-o-exclamation-circle')
                            ->body("Release IP {$record->framed_ip} for {$subscriberName}?")
                            ->warning()
                            ->send();
                    }),

                EditAction::make(),
                DeleteAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('assigned_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListIpAssignments::route('/'),
            'create' => Pages\CreateIpAssignment::route('/create'),
            'edit' => Pages\EditIpAssignment::route('/{record}/edit'),
        ];
    }
}
