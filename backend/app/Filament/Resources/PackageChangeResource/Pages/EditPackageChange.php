<?php

declare(strict_types=1);

namespace App\Filament\Resources\PackageChangeResource\Pages;

use App\Filament\Resources\PackageChangeResource;
use App\Models\PackageChange;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditPackageChange extends EditRecord
{
    protected static string $resource = PackageChangeResource::class;

    protected function getFormSchema(): array
    {
        return [
            Select::make('change_type')
                ->label('Change Type')
                ->options([
                    'immediate' => 'Immediate (Pro-rata)',
                    'scheduled' => 'Scheduled (Future Date)',
                    'cancel' => 'Cancel Pending',
                    'approve' => 'Approve Pending',
                ])
                ->required(),

            TextInput::make('subscriber_id')
                ->label('Subscriber ID')
                ->disabled(),

            TextInput::make('new_tariff_id')
                ->label('New Tariff ID')
                ->numeric()
                ->required()
                ->disabled(),

            TextInput::make('scheduled_at')
                ->label('Scheduled At')
                ->datetime()
                ->placeholder('Select date for scheduled change')
                ->visible(fn (array $state): bool => (($state['change_type'] ?? '') === 'scheduled')),

            TextInput::make('approval_notes')
                ->label('Approval Notes')
                ->maxLength(500)
                ->rows(3)
                ->visible(fn (array $state): bool => (($state['change_type'] ?? '') === 'approve')),

            Select::make('status')
                ->label('Status')
                ->options([
                    'pending' => 'Pending',
                    'completed' => 'Completed',
                    'cancelled' => 'Cancelled',
                    'approved' => 'Approved',
                ])
                ->required(),
        ];
    }

    protected function mutateFormDataBeforeUpdate(array $data): array
    {
        return $data;
    }

    protected function handleUpdate(): void
    {
        $data = $this->form->getState();
        $record = $this->getRecord();

        if (! $record instanceof PackageChange) {
            return;
        }

        $record->update([
            'change_type' => $data['change_type'] ?? $record->change_type,
            'new_tariff_id' => $data['new_tariff_id'] ?? $record->new_tariff_id,
            'scheduled_at' => $data['scheduled_at'] ?? $record->scheduled_at,
            'status' => $data['status'] ?? $record->status,
            'approval_notes' => $data['approval_notes'] ?? $record->approval_notes,
        ]);

        Notification::make()
            ->title('Package Change Updated')
            ->success()
            ->send();

        $this->redirect($this->getResource()::getUrl('index'));
    }
}
