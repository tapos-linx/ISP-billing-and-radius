<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customer360Resource\Pages;

use App\Filament\Resources\Customer360Resource;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\Tariff;
use App\Models\User;
use App\Services\Billing\DunningPipelineService;
use App\Services\Billing\InvoiceLifecycleService;
use App\Services\Billing\PlanChangeService;
use App\Services\Radius\RadiusCoaService;
use App\Services\Radius\RadiusSyncService;
use App\Services\Rbac\RbacService;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\ActionGroup;
use Illuminate\Support\Facades\Gate;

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

    /**
     * RBAC permission check that fails closed for guests.
     */
    private static function canCoa(): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        return app(RbacService::class)->can($user, 'radius.coa');
    }

    /**
     * Effective table actions registered through Customer360Resource::table().
     *
     * @return array<Action|ActionGroup>
     */
    public static function getQuickActions(): array
    {
        return [
            // 1. Sync RADIUS
            Action::make('sync_radius')
                ->label(__('crimson_obsidian.customer360.actions.sync_radius'))
                ->icon('heroicon-o-arrow-path')
                ->color('info')
                ->authorize(fn (Subscriber $record): bool => Gate::allows('update', $record))
                ->action(function (Subscriber $record): void {
                    abort_unless(Gate::allows('update', $record), 403);

                    app(RadiusSyncService::class)->syncSubscriberModel($record);

                    Notification::make()
                        ->title('RADIUS Synced')
                        ->body("Subscriber {$record->username} synced to FreeRADIUS (radcheck/radreply + Redis fast-path).")
                        ->success()
                        ->send();
                }),

            // 2. CoA Bandwidth Change
            Action::make('coa_bandwidth_change')
                ->label(__('crimson_obsidian.customer360.actions.coa_bandwidth_change'))
                ->icon('heroicon-o-adjustments-horizontal')
                ->color('warning')
                ->authorize(fn (Subscriber $record): bool => self::canCoa() && Gate::allows('update', $record))
                ->form([
                    TextInput::make('rate_limit')
                        ->label('New Rate Limit')
                        ->placeholder('e.g. 20M/20M')
                        ->required(),
                ])
                ->action(function (array $data, Subscriber $record): void {
                    abort_unless(self::canCoa() && Gate::allows('update', $record), 403);

                    $result = app(RadiusCoaService::class)->changeBandwidthForUser(
                        username: $record->username,
                        rateLimit: $data['rate_limit'],
                        subscriberId: $record->subscriber_id,
                    );

                    Notification::make()
                        ->title($result ? 'CoA Bandwidth Changed' : 'CoA Bandwidth Change Failed')
                        ->body("Rate limit for {$record->username} set to {$data['rate_limit']}.")
                        ->success()
                        ->send();
                }),

            // 3. PoD Disconnect
            Action::make('pod_disconnect')
                ->label(__('crimson_obsidian.customer360.actions.pod_disconnect'))
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->authorize(fn (Subscriber $record): bool => self::canCoa() && Gate::allows('update', $record))
                ->requiresConfirmation()
                ->action(function (Subscriber $record): void {
                    abort_unless(self::canCoa() && Gate::allows('update', $record), 403);

                    $result = app(RadiusCoaService::class)->disconnect(
                        username: $record->username,
                        subscriberId: $record->subscriber_id,
                    );

                    Notification::make()
                        ->title($result ? 'Session Disconnected' : 'PoD Disconnect Failed')
                        ->body("Live session for {$record->username} terminated via RFC 5176 PoD.")
                        ->success()
                        ->send();
                }),

            // 4. View Package Details
            Action::make('view_package_details')
                ->label(__('crimson_obsidian.customer360.actions.view_package_details'))
                ->icon('heroicon-o-document-text')
                ->color('gray')
                ->authorize(fn (Subscriber $record): bool => Gate::allows('view', $record))
                ->action(function (Subscriber $record): void {
                    abort_unless(Gate::allows('view', $record), 403);

                    $tariff = $record->tariff_id !== null
                        ? Tariff::query()
                            ->where('tenant_id', $record->tenant_id)
                            ->where('tariff_id', $record->tariff_id)
                            ->first()
                        : null;

                    Notification::make()
                        ->title('Package Details')
                        ->body(
                            'Plan: '.($tariff->name ?? 'N/A').
                            ' | Rate: '.($tariff->rate_limit ?? 'N/A').
                            ' | Price: BDT '.number_format((float) ($tariff->price_bdt ?? 0), 2)
                        )
                        ->info()
                        ->send();
                }),

            // 5. Change Plan (pro-rata)
            Action::make('change_plan')
                ->label(__('crimson_obsidian.customer360.actions.change_plan'))
                ->icon('heroicon-o-arrow-path')
                ->color('primary')
                ->authorize(fn (Subscriber $record): bool => Gate::allows('update', $record))
                ->form([
                    Select::make('new_tariff_id')
                        ->label('New Tariff')
                        ->options(fn (Subscriber $record): array => Tariff::query()
                            ->where('tenant_id', $record->tenant_id)
                            ->pluck('name', 'tariff_id')
                            ->all())
                        ->searchable()
                        ->preload()
                        ->required(),
                ])
                ->action(function (array $data, Subscriber $record): void {
                    abort_unless(Gate::allows('update', $record), 403);

                    $newTariffId = (int) ($data['new_tariff_id'] ?? 0);
                    $newTariff = Tariff::query()
                        ->where('tenant_id', $record->tenant_id)
                        ->where('tariff_id', $newTariffId)
                        ->first();

                    // Explicit tenant match before PlanChangeService (which uses withoutGlobalScopes()).
                    if ($newTariff === null || (int) $newTariff->tenant_id !== (int) $record->tenant_id) {
                        abort(403, __('crimson_obsidian.customer360.not_permitted'));
                    }

                    /** @var PlanChangeService $planChangeService */
                    $planChangeService = app(PlanChangeService::class);

                    $calc = $planChangeService->calculateProRata($record, $newTariff);
                    $result = $planChangeService->applyPlanChange($record, $newTariff->tariff_id);

                    Notification::make()
                        ->title('Plan Changed')
                        ->body(
                            "{$record->username}: {$calc['current_tariff']} → {$calc['new_tariff']}, ".
                            "pro-rata charge of BDT {$calc['net_adjustment_bdt']}"
                        )
                        ->success()
                        ->send();
                }),

            // 6. Issue Credit Note
            Action::make('issue_credit_note')
                ->label(__('crimson_obsidian.customer360.actions.issue_credit_note'))
                ->icon('heroicon-o-document-duplicate')
                ->color('warning')
                ->authorize(fn (Subscriber $record): bool => Gate::allows('view', $record) && Gate::allows('viewAny', Invoice::class))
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
                    abort_unless(Gate::allows('view', $record), 403);

                    $invoice = Invoice::query()
                        ->where('tenant_id', $record->tenant_id)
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

                    // Related invoice access is authorized independently of Subscriber access.
                    abort_unless(Gate::allows('update', $invoice), 403);

                    /** @var InvoiceLifecycleService $invoiceLifecycleService */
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
                ->label(__('crimson_obsidian.customer360.actions.process_refund'))
                ->icon('heroicon-o-currency-dollar')
                ->color('danger')
                ->authorize(fn (Subscriber $record): bool => Gate::allows('view', $record) && Gate::allows('viewAny', Payment::class))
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
                    abort_unless(Gate::allows('view', $record), 403);

                    $payment = Payment::query()
                        ->where('tenant_id', $record->tenant_id)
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

                    // Related payment access is authorized independently of Subscriber access.
                    abort_unless(Gate::allows('update', $payment), 403);

                    /** @var InvoiceLifecycleService $invoiceLifecycleService */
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
                ->label(__('crimson_obsidian.customer360.actions.set_vacation_mode'))
                ->icon('heroicon-o-sun')
                ->color('warning')
                ->authorize(fn (Subscriber $record): bool => Gate::allows('update', $record))
                ->form([
                    TextInput::make('duration_days')
                        ->label('Duration (Days)')
                        ->numeric()
                        ->required()
                        ->default(30),
                ])
                ->action(function (array $data, Subscriber $record): void {
                    abort_unless(Gate::allows('update', $record), 403);

                    /** @var DunningPipelineService $dunningPipelineService */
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
                ->label(__('crimson_obsidian.customer360.actions.view_billing_history'))
                ->icon('heroicon-o-clock')
                ->color('gray')
                ->authorize(fn (Subscriber $record): bool => Gate::allows('view', $record) && Gate::allows('viewAny', Invoice::class))
                ->action(function (Subscriber $record): void {
                    abort_unless(Gate::allows('view', $record) && Gate::allows('viewAny', Invoice::class), 403);

                    $invoices = Invoice::query()
                        ->where('tenant_id', $record->tenant_id)
                        ->where('subscriber_id', $record->subscriber_id)
                        ->orderBy('created_at', 'desc')
                        ->take(5)
                        ->get();

                    $total = $invoices->sum('total_bdt');

                    Notification::make()
                        ->title('Billing History')
                        ->body(
                            "{$invoices->count()} recent invoices, total BDT ".
                            number_format((float) $total, 2)
                        )
                        ->info()
                        ->send();
                }),
        ];
    }

    /**
     * @return array<Action|ActionGroup>
     */
    protected function getTableActions(): array
    {
        return self::getQuickActions();
    }
}
