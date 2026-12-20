<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Billing\DunningStateMachineInterface;
use App\Jobs\DispatchCoaDisconnectJob;
use App\Models\Invoice;
use App\Models\Subscriber;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class DunningStateMachine implements DunningStateMachineInterface
{
    private const VALID_STATES = ['active', 'grace', 'expired', 'suspended'];

    public function transition(string $subscriberId, string $targetState, ?string $reason = null): bool
    {
        if (! in_array($targetState, self::VALID_STATES, true)) {
            throw new InvalidArgumentException("Invalid dunning state: {$targetState}");
        }

        $subscriber = Subscriber::where('subscriber_id', $subscriberId)
            ->first();

        if (! $subscriber) {
            return false;
        }

        $username = $subscriber->username;
        $tenantId = (int) $subscriber->tenant_id;
        if ($tenantId <= 0) {
            throw new InvalidArgumentException("Subscriber {$subscriberId} is missing a valid positive tenant_id.");
        }

        $now = now();
        $updateData = [
            'dunning_state' => $targetState,
            'status' => $targetState,
        ];

        if ($targetState === 'suspended') {
            $updateData['suspended_at'] = $now;
        } elseif ($targetState === 'active') {
            $updateData['suspended_at'] = null;
        }

        DB::transaction(function () use ($subscriberId, $username, $tenantId, $targetState, $updateData, $reason, $now): void {
            PostgresTenantGuc::set($tenantId);

            DB::table('subscribers')
                ->where('subscriber_id', $subscriberId)
                ->where('tenant_id', $tenantId)
                ->update($updateData);

            // 1. Update FreeRADIUS radreply walled garden pool
            if (in_array($targetState, ['expired', 'suspended'], true)) {
                DB::table('radreply')->updateOrInsert(
                    [
                        'subscriber_id' => $subscriberId,
                        'username' => $username,
                        'tenant_id' => $tenantId,
                        'attribute' => 'Framed-Pool',
                    ],
                    [
                        'op' => ':=',
                        'value' => 'walled_garden_pool',
                    ]
                );
            } elseif ($targetState === 'active') {
                DB::table('radreply')
                    ->where('username', $username)
                    ->where('tenant_id', $tenantId)
                    ->where('attribute', 'Framed-Pool')
                    ->where('value', 'walled_garden_pool')
                    ->delete();
            }

            // 2. Audit in dunning_events
            $activeInvoice = Invoice::where('subscriber_id', $subscriberId)
                ->where('tenant_id', $tenantId)
                ->where('status', 'unpaid')
                ->latest('created_at')
                ->first();

            $invoiceId = $activeInvoice ? (string) $activeInvoice->invoice_id : (string) Str::uuid();

            DB::table('dunning_events')->insert([
                'tenant_id' => $tenantId,
                'subscriber_id' => $subscriberId,
                'invoice_id' => $invoiceId,
                'stage' => $targetState,
                'fee_assessed_bdt' => 0.00,
                'notes' => $reason ?? "Transitioned to {$targetState}",
                'created_at' => $now,
            ]);
        });

        // Dispatch CoA disconnect outside DB lock
        if (in_array($targetState, ['expired', 'suspended', 'active'], true)) {
            DispatchCoaDisconnectJob::dispatch(
                $username,
                $subscriberId,
                $tenantId
            )->onQueue('critical');
        }

        return true;
    }

    /**
     * @return array<string, int>
     */
    public function processDunningLifecycle(): array
    {
        $now = now();
        $counts = ['grace' => 0, 'expired' => 0, 'suspended' => 0];

        // 1. Active subscribers past expiration but with valid grace_until -> 'grace'
        $toGrace = DB::table('subscribers')
            ->where('status', 'active')
            ->where('expires_at', '<', $now)
            ->where('grace_until', '>', $now)
            ->get();

        foreach ($toGrace as $sub) {
            $this->transition((string) $sub->subscriber_id, 'grace', 'Subscription expired; moved to grace period');
            $counts['grace']++;
        }

        // 2. Subscribers past expiration and past grace -> 'expired'
        $toExpire = DB::table('subscribers')
            ->whereIn('status', ['active', 'grace'])
            ->where('expires_at', '<', $now)
            ->where(function ($q) use ($now): void {
                $q->whereNull('grace_until')
                    ->orWhere('grace_until', '<=', $now);
            })
            ->get();

        foreach ($toExpire as $sub) {
            $this->transition((string) $sub->subscriber_id, 'expired', 'Subscription expired and grace period lapsed');
            $counts['expired']++;
        }

        return $counts;
    }
}
