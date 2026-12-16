<?php

declare(strict_types=1);

namespace App\Filament\Resources\PackageChangeResource\Pages;

use App\Filament\Resources\PackageChangeResource;
use App\Models\PackageChange;
use App\Models\Subscriber;
use App\Models\Tariff;
use App\Services\Billing\PlanChangeService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;

class CreatePackageChange extends CreateRecord
{
    protected static string $resource = PackageChangeResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // Pre-calculate pro-rata for immediate changes so the charge is visible
        // before the record is persisted.
        if (($data['change_type'] ?? '') === 'immediate') {
            $subscriber = Subscriber::find($data['subscriber_id'] ?? null);
            $newTariffId = (int) ($data['new_tariff_id'] ?? 0);

            if ($subscriber && $newTariffId > 0) {
                $tariff = Tariff::find($newTariffId);

                if ($tariff) {
                    /** @var PlanChangeService $planChangeService */
                    /** @var Subscriber $subscriber */
                    $planChangeService = app(PlanChangeService::class);
                    $calc = $planChangeService->calculateProRata($subscriber, $tariff);

                    $data['net_adjustment_bdt'] = $calc['net_adjustment_bdt'];
                }
            }
        }

        return $data;
    }

    protected function handleCreate(): void
    {
        $data = $this->form->getState();

        $changeType = $data['change_type'] ?? 'immediate';

        $packageChange = PackageChange::create([
            'tenant_id' => $data['tenant_id'] ?? null,
            'package_id' => $data['package_id'] ?? null,
            'subscriber_id' => $data['subscriber_id'] ?? null,
            'change_type' => $changeType,
            'new_tariff_id' => $data['new_tariff_id'] ?? null,
            'scheduled_at' => $data['scheduled_at'] ?? null,
            'net_adjustment_bdt' => $data['net_adjustment_bdt'] ?? 0.00,
            'status' => 'pending',
            'approval_notes' => $data['approval_notes'] ?? null,
        ]);

        if ($changeType === 'immediate') {
            $this->applyImmediateChange($packageChange);
        }

        $this->redirect($this->getResource()::getUrl('index'));
    }

    private function applyImmediateChange(PackageChange $record): void
    {
        $subscriber = $record->subscriber;

        if (! $subscriber) {
            Notification::make()
                ->title('Error')
                ->body('Subscriber not found for this package change.')
                ->danger()
                ->send();

            return;
        }

        $newTariffId = (int) ($record->new_tariff_id ?? 0);

        if ($newTariffId <= 0) {
            Notification::make()
                ->title('Error')
                ->body('New tariff is required for an immediate change.')
                ->danger()
                ->send();

            return;
        }

        $tariff = Tariff::find($newTariffId);

        if (! $tariff) {
            Notification::make()
                ->title('Error')
                ->body('New tariff not found.')
                ->danger()
                ->send();

            return;
        }

        /** @var PlanChangeService $planChangeService */
        $planChangeService = app(PlanChangeService::class);

        /** @var Subscriber $subscriber */
        $calc = $planChangeService->calculateProRata($subscriber, $tariff);
        $result = $planChangeService->applyPlanChange($subscriber, $newTariffId);

        $record->update([
            'executed_at' => now(),
            'status' => 'completed',
            'net_adjustment_bdt' => $calc['net_adjustment_bdt'],
        ]);

        Notification::make()
            ->title('Plan Change Applied')
            ->body("Immediate plan change from {$calc['current_tariff']} to {$calc['new_tariff']} with pro-rata charge of BDT {$calc['net_adjustment_bdt']}")
            ->success()
            ->send();
    }
}
