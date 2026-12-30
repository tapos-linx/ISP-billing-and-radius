<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\CashCollection;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Phase 2 Task 3: Read-only printable thermal receipt payload builder (58mm/80mm).
 *
 * Strictly read-only, tenant-scoped, exact decimal string currency output,
 * and never exposes internal credentials, tokens, or cross-tenant records.
 */
class CashReceiptService
{
    public const PAPER_58MM = '58mm';

    public const PAPER_80MM = '80mm';

    /** @var list<string> */
    public const SUPPORTED_PAPER_WIDTHS = [
        self::PAPER_58MM,
        self::PAPER_80MM,
    ];

    /**
     * Build a structured thermal-friendly receipt payload for a cash collection.
     *
     * @return array<string, mixed>
     */
    public function buildThermalPayload(CashCollection $collection, string $paperWidth = self::PAPER_80MM): array
    {
        if (! in_array($paperWidth, self::SUPPORTED_PAPER_WIDTHS, true)) {
            throw new InvalidArgumentException("Unsupported thermal paper width: {$paperWidth}");
        }

        $tenantId = (int) $collection->tenant_id;

        /** @var Tenant|null $tenant */
        $tenant = $collection->relationLoaded('tenant')
            ? $collection->getRelation('tenant')
            : Tenant::query()->whereKey($tenantId)->first();

        /** @var Subscriber|null $subscriber */
        $subscriber = $collection->relationLoaded('subscriber')
            ? $collection->getRelation('subscriber')
            : Subscriber::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('subscriber_id', $collection->subscriber_id)
                ->first();

        /** @var User|null $collector */
        $collector = $collection->relationLoaded('collector')
            ? $collection->getRelation('collector')
            : ($collection->collector_id !== null
                ? User::query()
                    ->where('tenant_id', $tenantId)
                    ->whereKey((int) $collection->collector_id)
                    ->first()
                : null);

        $amountBdt = $this->normalizeAmountBdt((string) $collection->getRawOriginal('amount_bdt'));
        $receiptNumber = (string) $collection->receipt_number;
        $status = (string) $collection->status;
        $rawCollectedAt = $collection->getAttribute('collected_at');
        $collectedAt = $rawCollectedAt instanceof DateTimeInterface
            ? CarbonImmutable::instance($rawCollectedAt)->toIso8601String()
            : (is_string($rawCollectedAt) && $rawCollectedAt !== '' ? CarbonImmutable::parse($rawCollectedAt)->toIso8601String() : null);
        $lineWidth = $paperWidth === self::PAPER_58MM ? 32 : 48;

        $header = [
            'tenant_id' => $tenantId,
            'isp_name' => $tenant !== null ? (string) $tenant->name : 'ISP',
            'support_phone' => $tenant !== null && $tenant->contact_phone !== null ? (string) $tenant->contact_phone : null,
            'support_email' => $tenant !== null && $tenant->contact_email !== null ? (string) $tenant->contact_email : null,
        ];

        $subscriberInfo = [
            'id' => (string) $collection->subscriber_id,
            'name' => $subscriber !== null ? (string) ($subscriber->username ?? '') : null,
        ];

        $collectorInfo = [
            'id' => $collection->collector_id !== null ? (int) $collection->collector_id : null,
            'name' => $collector !== null ? (string) $collector->name : null,
        ];

        $approverId = $collection->getAttribute('approved_by');
        /** @var User|null $approver */
        $approver = $collection->relationLoaded('approvedBy')
            ? $collection->getRelation('approvedBy')
            : ($approverId !== null
                ? User::query()
                    ->where('tenant_id', $tenantId)
                    ->whereKey((int) $approverId)
                    ->first()
                : null);

        $approverInfo = [
            'id' => $approverId !== null ? (int) $approverId : null,
            'name' => $approver !== null ? (string) $approver->name : null,
        ];

        $maskedReference = $this->maskReference($collection->deposit_reference);

        return [
            'format' => 'thermal',
            'paper_width' => $paperWidth,
            'line_width' => $lineWidth,
            'header' => $header,
            'collection_id' => (string) $collection->collection_id,
            'receipt_number' => $receiptNumber,
            'collected_at' => $collectedAt,
            'status' => $status,
            'currency' => 'BDT',
            'amount_bdt' => $amountBdt,
            'zone_id' => $collection->zone_id !== null ? (int) $collection->zone_id : null,
            'invoice_id' => $collection->invoice_id !== null ? (string) $collection->invoice_id : null,
            'subscriber' => $subscriberInfo,
            'collector' => $collectorInfo,
            'approver' => $approverInfo,
            'reference' => $maskedReference,
            'lines' => $this->buildThermalLines(
                lineWidth: $lineWidth,
                header: $header,
                receiptNumber: $receiptNumber,
                collectedAt: $collectedAt,
                subscriber: $subscriberInfo,
                collector: $collectorInfo,
                amountBdt: $amountBdt,
                status: $status,
                maskedReference: $maskedReference,
            ),
        ];
    }

    /**
     * Normalize an exact decimal BDT string without floating-point arithmetic.
     */
    private function normalizeAmountBdt(string $raw): string
    {
        $trimmed = trim($raw);
        if (preg_match('/^\d+(?:\.\d{1,2})?$/', $trimmed) !== 1) {
            throw new InvalidArgumentException("Invalid exact decimal BDT amount: {$trimmed}");
        }

        [$whole, $frac] = array_pad(explode('.', $trimmed, 2), 2, '');

        return $whole.'.'.str_pad($frac, 2, '0');
    }

    /**
     * Mask deposit/external references so only safe tail characters are exposed.
     */
    private function maskReference(?string $reference): ?string
    {
        if ($reference === null) {
            return null;
        }

        $trimmed = trim($reference);
        if ($trimmed === '') {
            return null;
        }

        $length = mb_strlen($trimmed);
        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        return str_repeat('*', min($length - 4, 8)).mb_substr($trimmed, -4);
    }

    /**
     * @param  array<string, mixed>  $header
     * @param  array<string, mixed>  $subscriber
     * @param  array<string, mixed>  $collector
     * @return list<string>
     */
    private function buildThermalLines(
        int $lineWidth,
        array $header,
        string $receiptNumber,
        ?string $collectedAt,
        array $subscriber,
        array $collector,
        string $amountBdt,
        string $status,
        ?string $maskedReference,
    ): array {
        $separator = str_repeat('-', $lineWidth);
        $lines = [
            mb_substr((string) $header['isp_name'], 0, $lineWidth),
            $separator,
            "Receipt: {$receiptNumber}",
            'Date: '.($collectedAt ?? 'N/A'),
            'Status: '.strtoupper($status),
            'Subscriber: '.($subscriber['name'] ?: $subscriber['id']),
            'Sub ID: '.$subscriber['id'],
            'Collector: '.($collector['name'] ?: ($collector['id'] !== null ? (string) $collector['id'] : 'N/A')),
            $separator,
            "AMOUNT (BDT): {$amountBdt}",
        ];

        if ($maskedReference !== null) {
            $lines[] = "Ref: {$maskedReference}";
        }

        $lines[] = $separator;
        $lines[] = 'Thank you for your payment.';

        return $lines;
    }
}
