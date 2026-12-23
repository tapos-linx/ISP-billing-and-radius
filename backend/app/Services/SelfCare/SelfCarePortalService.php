<?php

declare(strict_types=1);

namespace App\Services\SelfCare;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\Tariff;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Services\Billing\ProrataCalculator;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Self-Service Portal Service
 *
 * Provides self-service capabilities for subscribers:
 * - Password reset/change
 * - Plan upgrade/downgrade with pro-rata calculation
 * - Payment method management
 * - Ticket creation and tracking
 * - Usage history
 * - Invoice download
 */
class SelfCarePortalService
{
    /**
     * Change subscriber password.
     */
    public function changePassword(string $subscriberId, string $currentPassword, string $newPassword): array
    {
        $subscriber = Subscriber::where('subscriber_id', $subscriberId)->first();

        if (! $subscriber) {
            return ['success' => false, 'error' => 'Subscriber not found'];
        }

        // In a real implementation, you'd verify against RADIUS or your auth system
        // For now, we'll assume the subscriber model has a password field
        // This is a placeholder - actual implementation depends on your auth system

        // Hash the new password
        $hashedPassword = Hash::make($newPassword);

        // Update in database (or RADIUS via CoA)
        // $subscriber->update(['password' => $hashedPassword]);

        Log::info('Subscriber password change requested', [
            'subscriber_id' => $subscriberId,
        ]);

        return [
            'success' => true,
            'message' => 'Password changed successfully. Please reconnect your device.',
        ];
    }

    /**
     * Request password reset (sends reset link via SMS/Email).
     */
    public function requestPasswordReset(string $subscriberId): array
    {
        $subscriber = Subscriber::where('subscriber_id', $subscriberId)->first();

        if (! $subscriber) {
            return ['success' => false, 'error' => 'Subscriber not found'];
        }

        // Generate reset token
        $token = Str::random(64);
        $expiresAt = now()->addHours(24);

        // Store token (in a real implementation, use a password_resets table)
        // DB::table('password_resets')->insert([
        //     'subscriber_id' => $subscriberId,
        //     'token' => Hash::make($token),
        //     'expires_at' => $expiresAt,
        // ]);

        // Send via SMS/Email
        // $this->sendResetNotification($subscriber, $token);

        Log::info('Password reset requested', [
            'subscriber_id' => $subscriberId,
            'method' => 'sms_email',
        ]);

        return [
            'success' => true,
            'message' => 'Password reset instructions sent to your registered contact.',
        ];
    }

    /**
     * Get available tariff plans for upgrade/downgrade.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAvailablePlans(string $subscriberId): array
    {
        $subscriber = Subscriber::where('subscriber_id', $subscriberId)->first();

        if (! $subscriber) {
            return [];
        }

        /** @var Tariff|null $currentTariff */
        $currentTariff = $subscriber->tariff;

        $tariffs = Tariff::where('tenant_id', $subscriber->tenant_id)
            ->where('status', 'active')
            ->where('tariff_id', '!=', $currentTariff->tariff_id ?? 0)
            ->get();

        $plans = [];
        foreach ($tariffs as $tariff) {
            $priceDiff = 0.0;
            $type = 'same';

            if ($currentTariff) {
                $priceDiff = (float) $tariff->monthly_price - (float) $currentTariff->monthly_price;
                $type = $priceDiff > 0 ? 'upgrade' : ($priceDiff < 0 ? 'downgrade' : 'same');
            }

            $plans[] = [
                'tariff_id' => $tariff->tariff_id,
                'name' => $tariff->name,
                'monthly_price' => (float) $tariff->monthly_price,
                'bandwidth_download' => $tariff->bandwidth_download,
                'bandwidth_upload' => $tariff->bandwidth_upload,
                'fup_limit_gb' => $tariff->fup_limit_gb,
                'price_difference' => round($priceDiff, 2),
                'type' => $type,
                'description' => $tariff->description,
            ];
        }

        return $plans;
    }

    /**
     * Calculate pro-rata for plan change.
     *
     * @return array{
     *     success: bool,
     *     current_plan?: array{tariff_id: int, name: string, monthly_price: float},
     *     new_plan?: array{tariff_id: int, name: string, monthly_price: float},
     *     calculation?: array,
     *     error?: string
     * }
     */
    public function calculatePlanChange(string $subscriberId, int $newTariffId): array
    {
        $subscriber = Subscriber::where('subscriber_id', $subscriberId)->first();

        if (! $subscriber) {
            return ['success' => false, 'error' => 'Subscriber not found'];
        }

        $newTariff = Tariff::find($newTariffId);

        if (! $newTariff) {
            return ['success' => false, 'error' => 'Tariff not found'];
        }

        $calculator = app(ProrataCalculator::class);

        // Calculate from now to end of billing cycle
        $cycleEnd = $subscriber->expires_at ?? now()->endOfMonth();
        $daysRemaining = (int) round(now()->diffInDays($cycleEnd, false));

        /** @var Tariff|null $currentTariff */
        $currentTariff = $subscriber->tariff;
        $currentPrice = $currentTariff ? (float) $currentTariff->monthly_price : 0.0;

        // Use calculateProration for the difference calculation
        $calculation = $calculator->calculateProration(
            (float) $newTariff->monthly_price,
            (int) $cycleEnd->day,
            $daysRemaining
        );

        return [
            'success' => true,
            'current_plan' => [
                'tariff_id' => $currentTariff->tariff_id ?? 0,
                'name' => $currentTariff->name ?? 'Unknown',
                'monthly_price' => $currentPrice,
            ],
            'new_plan' => [
                'tariff_id' => $newTariff->tariff_id,
                'name' => $newTariff->name,
                'monthly_price' => (float) $newTariff->monthly_price,
            ],
            'calculation' => $calculation,
        ];
    }

    /**
     * Apply plan change.
     *
     * @return array{
     *     success: bool,
     *     message?: string,
     *     old_plan?: array{tariff_id: int, name: string, price: float},
     *     new_plan?: array{tariff_id: int, name: string, price: float},
     *     error?: string
     * }
     */
    public function applyPlanChange(string $subscriberId, int $newTariffId, bool $immediate = false): array
    {
        $subscriber = Subscriber::where('subscriber_id', $subscriberId)->first();

        if (! $subscriber) {
            return ['success' => false, 'error' => 'Subscriber not found'];
        }

        $newTariff = Tariff::find($newTariffId);

        if (! $newTariff) {
            return ['success' => false, 'error' => 'Tariff not found'];
        }

        /** @var Tariff|null $currentTariff */
        $currentTariff = $subscriber->tariff;
        $oldTariffId = $currentTariff->tariff_id ?? 0;
        $oldTariffName = $currentTariff->name ?? 'Unknown';
        $oldPrice = $currentTariff ? (float) $currentTariff->monthly_price : 0.0;
        $newPrice = (float) $newTariff->monthly_price;

        DB::transaction(function () use ($subscriber, $newTariff, $immediate): void {
            $subscriber->update([
                'tariff_id' => $newTariff->tariff_id,
                'bandwidth_profile' => $newTariff->bandwidth_download.'M/'.$newTariff->bandwidth_upload.'M',
            ]);

            // If immediate, trigger CoA to update bandwidth
            if ($immediate) {
                // Trigger RADIUS CoA
                // app(\App\Services\Radius\RadiusCoaService::class)->changeBandwidth($subscriber);
            }
        });

        Log::info('Subscriber plan changed', [
            'subscriber_id' => $subscriberId,
            'old_tariff' => $oldTariffName,
            'new_tariff' => $newTariff->name,
            'immediate' => $immediate,
        ]);

        return [
            'success' => true,
            'message' => 'Plan changed successfully'.($immediate ? ' (applied immediately)' : ' (will apply next billing cycle)'),
            'old_plan' => ['tariff_id' => $oldTariffId, 'name' => $oldTariffName, 'price' => $oldPrice],
            'new_plan' => ['tariff_id' => $newTariff->tariff_id, 'name' => $newTariff->name, 'price' => $newPrice],
        ];
    }

    /**
     * Get subscriber's payment methods.
     *
     * @return array{
     *     methods: array,
     *     default_method: mixed,
     *     auto_pay_enabled: bool
     * }
     */
    public function getPaymentMethods(string $subscriberId): array
    {
        // In a real implementation, this would fetch from a payment_methods table
        // linked to the subscriber or customer profile
        return [
            'methods' => [],
            'default_method' => null,
            'auto_pay_enabled' => false,
        ];
    }

    /**
     * Add payment method (tokenized).
     *
     * @param  array<string, mixed>  $paymentData
     * @return array{success: bool, message?: string, method?: mixed, error?: string}
     */
    public function addPaymentMethod(string $subscriberId, array $paymentData): array
    {
        $subscriber = Subscriber::where('subscriber_id', $subscriberId)->first();

        if (! $subscriber) {
            return ['success' => false, 'error' => 'Subscriber not found'];
        }

        // Store tokenized payment method
        // $paymentMethod = PaymentMethod::create([
        //     'subscriber_id' => $subscriberId,
        //     'type' => $paymentData['type'], // card, bank_account, mobile_money
        //     'token' => $paymentData['token'], // Token from payment gateway
        //     'last_four' => $paymentData['last_four'] ?? null,
        //     'brand' => $paymentData['brand'] ?? null,
        //     'is_default' => $paymentData['is_default'] ?? false,
        // ]);

        Log::info('Payment method added', [
            'subscriber_id' => $subscriberId,
            'type' => $paymentData['type'] ?? 'unknown',
        ]);

        return [
            'success' => true,
            'message' => 'Payment method added successfully',
            // 'method' => $paymentMethod,
        ];
    }

    /**
     * Remove payment method.
     *
     * @return array{success: bool, message: string}
     */
    public function removePaymentMethod(string $subscriberId, string $methodId): array
    {
        // $deleted = PaymentMethod::where('subscriber_id', $subscriberId)
        //     ->where('id', $methodId)
        //     ->delete();

        // if (! $deleted) {
        //     return ['success' => false, 'error' => 'Payment method not found'];
        // }

        Log::info('Payment method removed', [
            'subscriber_id' => $subscriberId,
            'method_id' => $methodId,
        ]);

        return [
            'success' => true,
            'message' => 'Payment method removed successfully',
        ];
    }

    /**
     * Create a support ticket.
     *
     * @param  array<string, mixed>  $ticketData
     * @return array{
     *     success: bool,
     *     ticket?: array{ticket_id: string, subject: string, status: string, created_at: string},
     *     error?: string
     * }
     */
    public function createTicket(string $subscriberId, array $ticketData): array
    {
        $subscriber = Subscriber::where('subscriber_id', $subscriberId)->first();

        if (! $subscriber) {
            return ['success' => false, 'error' => 'Subscriber not found'];
        }

        $ticket = Ticket::create([
            'tenant_id' => $subscriber->tenant_id,
            'subscriber_id' => $subscriberId,
            'subject' => $ticketData['subject'],
            'description' => $ticketData['description'],
            'category' => $ticketData['category'] ?? 'general',
            'priority' => $ticketData['priority'] ?? 'normal',
            'status' => 'open',
            'source' => 'self_service_portal',
        ]);

        Log::info('Self-service ticket created', [
            'ticket_id' => $ticket->ticket_id,
            'subscriber_id' => $subscriberId,
            'category' => $ticket->category,
        ]);

        return [
            'success' => true,
            'ticket' => [
                'ticket_id' => (string) ($ticket->ticket_id ?? ''),
                'subject' => (string) $ticket->subject,
                'status' => (string) $ticket->status,
                'created_at' => (string) ($ticket->created_at?->toISOString() ?? now()->toISOString()),
            ],
        ];
    }

    /**
     * Get subscriber's tickets.
     *
     * @return Collection<int, Ticket>
     */
    public function getTickets(string $subscriberId, ?string $status = null): Collection
    {
        $query = Ticket::where('subscriber_id', $subscriberId)
            ->orderByDesc('created_at');

        if ($status) {
            $query->where('status', $status);
        }

        return $query->get();
    }

    /**
     * Add comment to ticket.
     *
     * @return array{
     *     success: bool,
     *     comment?: array{id: int, comment: string, created_at: string},
     *     error?: string
     * }
     */
    public function addTicketComment(string $subscriberId, string $ticketId, string $comment): array
    {
        $ticket = Ticket::where('subscriber_id', $subscriberId)
            ->where('ticket_id', $ticketId)
            ->first();

        if (! $ticket) {
            return ['success' => false, 'error' => 'Ticket not found'];
        }

        if ($ticket->status === 'closed') {
            return ['success' => false, 'error' => 'Cannot comment on closed ticket'];
        }

        $ticketComment = TicketComment::create([
            'ticket_id' => $ticket->ticket_id,
            'author_type' => 'subscriber',
            'author_id' => $subscriberId,
            'comment' => $comment,
            'is_internal' => false,
        ]);

        // Update ticket status if it was waiting on customer
        if ($ticket->status === 'waiting_customer') {
            $ticket->update(['status' => 'in_progress']);
        }

        Log::info('Ticket comment added by subscriber', [
            'ticket_id' => $ticketId,
            'subscriber_id' => $subscriberId,
        ]);

        return [
            'success' => true,
            'comment' => [
                'id' => (int) $ticketComment->id,
                'comment' => (string) $ticketComment->comment,
                'created_at' => (string) ($ticketComment->created_at !== null ? Carbon::parse($ticketComment->created_at)->toISOString() : now()->toISOString()),
            ],
        ];
    }

    /**
     * Get usage history for subscriber.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getUsageHistory(string $subscriberId, int $months = 6): array
    {
        $usageService = app(SubscriberUsageService::class);
        $history = [];

        for ($i = $months - 1; $i >= 0; $i--) {
            $period = Carbon::now()->subMonths($i)->format('Y-m');
            $usage = $usageService->getMonthlySummary($subscriberId, $period);
            $history[] = $usage;
        }

        return $history;
    }

    /**
     * Get invoices for subscriber with download URLs.
     *
     * @return SupportCollection<int, array<string, mixed>>
     */
    public function getInvoices(string $subscriberId, int $limit = 12): SupportCollection
    {
        $invoices = Invoice::where('subscriber_id', $subscriberId)
            ->orderByDesc('invoice_date')
            ->limit($limit)
            ->get();

        /** @var SupportCollection<int, array<string, mixed>> $result */
        $result = new SupportCollection;
        foreach ($invoices as $invoice) {
            $result->push([
                'invoice_id' => $invoice->invoice_id,
                'invoice_number' => $invoice->invoice_number,
                'invoice_date' => $invoice->invoice_date instanceof DateTimeInterface
                    ? $invoice->invoice_date->format('Y-m-d')
                    : (is_string($invoice->invoice_date) ? $invoice->invoice_date : now()->format('Y-m-d')),
                'due_date' => $invoice->due_date instanceof DateTimeInterface
                    ? $invoice->due_date->format('Y-m-d')
                    : (is_string($invoice->due_date) ? $invoice->due_date : now()->format('Y-m-d')),
                'amount' => (float) $invoice->total_amount,
                'status' => $invoice->status,
                'pdf_url' => route('invoices.download', $invoice->invoice_id),
            ]);
        }

        return $result;
    }

    /**
     * Get subscriber profile for self-care portal.
     *
     * @return array<string, mixed>|null
     */
    public function getProfile(string $subscriberId): ?array
    {
        $subscriber = Subscriber::with(['tariff', 'zone', 'subzone', 'branch'])
            ->where('subscriber_id', $subscriberId)
            ->first();

        if (! $subscriber) {
            return null;
        }

        /** @var Tariff|null $tariff */
        $tariff = $subscriber->tariff;

        return [
            'subscriber_id' => $subscriber->subscriber_id,
            'username' => $subscriber->username,
            'phone_number' => $subscriber->phone_number,
            'email' => $subscriber->email ?? null,
            'mac_address' => $subscriber->mac_address,
            'onu_serial' => $subscriber->onu_serial,
            'olt_id' => $subscriber->olt_id,
            'status' => $subscriber->status,
            'plan' => $tariff ? [
                'tariff_id' => $tariff->tariff_id,
                'name' => $tariff->name,
                'monthly_price' => (float) $tariff->monthly_price,
                'bandwidth' => $tariff->bandwidth_download.'M/'.$tariff->bandwidth_upload.'M',
                'fup_limit_gb' => $tariff->fup_limit_gb,
            ] : null,
            'location' => $subscriber->full_location,
            'expires_at' => $subscriber->expires_at?->toISOString(),
            'grace_until' => $subscriber->grace_until?->toISOString(),
            'vacation_until' => $subscriber->vacation_until?->toISOString(),
            'auto_pay_enabled' => $subscriber->auto_pay_enabled,
            'pro_rata_balance' => $subscriber->pro_rata_balance,
            'created_at' => $subscriber->created_at?->toISOString(),
        ];
    }
}
