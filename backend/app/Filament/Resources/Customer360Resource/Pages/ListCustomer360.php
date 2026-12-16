<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customer360Resource\Pages;

use App\Filament\Resources\Customer360Resource;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\Tariff;
use App\Services\Billing\DunningPipelineService;
use App\Services\Billing\InvoiceLifecycleService;
use App\Services\Billing\PlanChangeService;
use App\Services\Radius\RadiusCoaService;
use App\Services\Radius\RadiusSyncService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

/**
 * P0-13: Customer 360 Dashboard list page.
 *
 * Displays a unified subscriber view with 9 quick actions, each backed by a
 * domain service and (where applicable) RADIUS sync:
 *
 *  1. Sync RADIUS          -> RadiusSyncService::syncSubscriberModel()
 *  2. CoA Bandwidth Change -> RadiusCoaService::changeBandwidthForUser()
 *  3. PoD Disconnect       -> RadiusCoaService::disconnect()
 *  4. View Package Details -> subscriber tariff summary
 *  5. Change Plan          -> PlanChangeService (pro-rata + apply)
 *  6. Issue Credit Note    -> InvoiceLifecycleService::issueCreditNote()
 *  7. Process Refund       -> InvoiceLifecycleService::processRefund()
 *  8. Set Vacation Mode    -> DunningPipelineService::setVacationMode()
 *  9. View Billing History -> subscriber invoice summary
 */
class ListCustomer360 extends ListRecords
{
    protected static string $resource = Customer360Resource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getTableActions(): array
    {
        return [
            // 1. Sync RADIUS
            Action::make('sync_radius')
                ->label('Sync RADIUS')
                ->icon('heroicon-o-arrow-path')
                ->color('info')
                ->action(function (Subscriber $record): void {
                    app(RadiusSyncService::class)->syncSubscriberModel($record);

                    Notification::make()
                        ->title('RADIUS Synced')
                        ->body("Subscriber {$record->username} synced to FreeRADIUS (radcheck/radreply + Redis fast-path).")
                        ->success()
                        ->send();
                }),

            // 2. CoA Bandwidth Change
            Action::make('coa_bandwidth_change')
                ->label('CoA Bandwidth Change')
                ->icon('heroicon-o-sliders-horizontal')
                ->color('warning')
                ->form([
                    TextInput::make('rate_limit')
                        ->label('New Rate Limit')
                        ->placeholder('e.g. 20M/20M')
                        ->required(),
                ])
                ->action(function (array $data, Subscriber $record): void {
                    $result = app(RadiusCoaService::class)->changeBandwidthForUser(
                        username: $record->username,
                        rateLimit: $data['rate_limit'],
                        subscriberId: $record->subscriber_id,
                    );

                    Notification::make()
                        ->title($result ? 'CoA Bandwidth Changed' : 'CoA Bandwidth Change Failed')
                        ->body("Rate limit for {$record->username} set to {$data['rate_limit']}.")
                        ->success($result)
                        ->send();
                }),

            // 3. PoD Disconnect
            Action::make('pod_disconnect')
                ->label('PoD Disconnect')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->requiresConfirmation()
                ->action(function (Subscriber $record): void {
                    $result = app(RadiusCoaService::class)->disconnect(
                        username: $record->username,
                        subscriberId: $record->subscriber_id,
                    );

                    Notification::make()
                        ->title($result ? 'Session Disconnected' : 'PoD Disconnect Failed')
                        ->body("Live session for {$record->username} terminated via RFC 5176 PoD.")
                        ->success($result)
                        ->send();
                }),

            // 4. View Package Details
            Action::make('view_package_details')
                ->label('View Package Details')
                ->icon('heroicon-o-document-text')
                ->color('gray')
                ->action(function (Subscriber $record): void {
                    $tariff = $record->tariff;

                    Notification::make()
                        ->title('Package Details')
                        ->body(
                            'Plan: ' . ($tariff?->name ?? 'N/A') .
                            ' | Rate: ' . ($tariff?->rate_limit ?? 'N/A') .
                            ' | Price: BDT ' . number_format((float) ($tariff?->price_bdt ?? 0), 2)
                        )
                        ->info()
                        ->send();
                }),

            // 5. Change Plan (pro-rata)
            Action::make('change_plan')
                ->label('Change Plan')
                ->icon('heroicon-o-arrow-path')
                ->color('primary')
                ->form([
                    Select::make('new_tariff_id')
                        ->label('New Tariff')
                        ->options(fn (): array => Tariff::query()->pluck('name', 'tariff_id')->all())
                        ->searchable()
                        ->preload()
                        ->required(),
                ])
                ->action(function (array $data, Subscriber $record): void {
                    $newTariffId = (int) ($data['new_tariff_id'] ?? 0);
                    $newTariff = Tariff::find($newTariffId);

                    if (! $newTariff) {
                        Notification::make()
                            ->title('Error')
                            ->body('New tariff not found.')
                            ->danger()
                            ->send();

                        return;
                    }

                    /** @var \App\Services\Billing\PlanChangeService $planChangeService */
                    $planChangeService = app(PlanChangeService::class);

                    $calc = $planChangeService->calculateProRata($record, $newTariff);
                    $result = $planChangeService->applyPlanChange($record, $newTariff->tariff_id);

                    Notification::make()
                        ->title('Plan Changed')
                        ->body(
                            "{$record->username}: {$calc['current_tariff']} → {$calc['new_tariff']}, " .
                            "pro-rata charge of BDT {$calc['net_adjustment_bdt']}"
                        )
                        ->success($result['success'] ?? false)
                        ->send();
                }),

            // 6. Issue Credit Note
            Action::make('issue_credit_note')
                ->label('Issue Credit Note')
                ->icon('heroicon-o-document-duplicate')
                ->color('warning')
                ->form([
                    TextInput::make('amount')
                        ->label('Amount (BDT)')
                        ->numeric()
                        ->required(),
                    TextInput::make('reason')
                        ->label('Reason')
                        ->maxLength(255)
                        ->required(),
                ])
                ->action(function (array $data, Subscriber $record): void {
                    $invoice = Invoice::query()
                        ->where('subscriber_id', $record->subscriber_id)
                        ->where('status', '!=', 'paid')
                        ->latest('due_date')
                        ->first();

                    if (! $invoice) {
                        Notification::make()
                            ->title('Error')
                            ->body('No unpaid invoice found for this subscriber.')
                            ->danger()
                            ->send();

                        return;
                    }

                    /** @var \App\Services\Billing\InvoiceLifecycleService $invoiceLifecycleService */
                    $invoiceLifecycleService = app(InvoiceLifecycleService::class);

                    try {
                        $creditNote = $invoiceLifecycleService->issueCreditNote(
                            $invoice,
                            (float) $data['amount'],
                            $data['reason'],
                        );

                        Notification::make()
                            ->title('Credit Note Issued')
                            ->body("CN {$creditNote->credit_note_number} for BDT {$data['amount']}.")
                            ->success()
                            ->send();
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Error')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            // 7. Process Refund
            Action::make('process_refund')
                ->label('Process Refund')
                ->icon('heroicon-o-currency-dollar')
                ->color('danger')
                ->form([
                    TextInput::make('amount')
                        ->label('Amount (BDT)')
                        ->numeric()
                        ->required(),
                    TextInput::make('reason')
                        ->label('Reason')
                        ->maxLength(255)
                        ->required(),
                    Select::make('method')
                        ->label('Method')
                        ->options([
                            'bkash' => 'bKash',
                            'nagad' => 'Nagad',
                            'bank' => 'Bank Transfer',
                        ])
                        ->default('bkash')
                        ->required(),
                ])
                ->action(function (array $data, Subscriber $record): void {
                    $payment = Payment::query()
                        ->where('subscriber_id', $record->subscriber_id)
                        ->latest('created_at')
                        ->first();

                    if (! $payment) {
                        Notification::make()
                            ->title('Error')
                            ->body('No payment found for this subscriber.')
                            ->danger()
                            ->send();

                        return;
                    }

                    /** @var \App\Services\Billing\InvoiceLifecycleService $invoiceLifecycleService */
                    $invoiceLifecycleService = app(InvoiceLifecycleService::class);

                    try {
                        $refund = $invoiceLifecycleService->processRefund(
                            $payment,
                            (float) $data['amount'],
                            $data['reason'],
                            $data['method'],
                        );

                        Notification::make()
                            ->title('Refund Processed')
                            ->body("REF {$refund->refund_number} for BDT {$data['amount']}.")
                            ->success()
                            ->send();
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Error')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            // 8. Set Vacation Mode
            Action::make('set_vacation_mode')
                ->label('Set Vacation Mode')
                ->icon('heroicon-o-beach')
                ->color('warning')
                ->form([
                    TextInput::make('duration_days')
                        ->label('Duration (Days)')
                        ->numeric()
                        ->min(15)
                        ->max(90)
                        ->required()
                        ->default(30),
                ])
                ->action(function (array $data, Subscriber $record): void {
                    /** @var \App\Services\Billing\DunningPipelineService $dunningPipelineService */
                    $dunningPipelineService = app(DunningPipelineService::class);

                    try {
                        $result = $dunningPipelineService->setVacationMode(
                            $record,
                            (int) $data['duration_days'],
                            'Customer 360 quick action',
                        );

                        Notification::make()
                            ->title('Vacation Mode Activated')
                            ->body("{$record->username} suspended until {$result['vacation_until']}.")
                            ->success()
                            ->send();
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Error')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            // 9. View Billing History
            Action::make('view_billing_history')
                ->label('View Billing History')
                ->icon('heroicon-o-clock')
                ->color('gray')
                ->action(function (Subscriber $record): void {
                    $invoices = Invoice::query()
                        ->where('subscriber_id', $record->subscriber_id)
                        ->orderBy('created_at', 'desc')
                        ->take(5)
                        ->get();

                    $total = $invoices->sum('total_bdt');

                    Notification::make()
                        ->title('Billing History')
                        ->body(
                            "{$invoices->count()} recent invoices, total BDT " .
                            number_format((float) $total, 2)
                        )
                        ->info()
                        ->send();
                }),
        ];
    }
}
