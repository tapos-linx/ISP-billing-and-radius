<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * P2-01: Fund Transfer API Resource
 *
 * Standardized API response format for fund transfers with maker-checker status.
 */
class FundTransferResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  request  $request
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        return [
            'status' => $this->status,
            'data' => $this->whenLoaded(['fromWallet', 'toWallet', 'ledgerEntry']),
            'error' => null,
            'meta' => [
                'transfer_id' => $this->transfer_id,
                'reference_id' => $this->reference_id,
                'tenant_id' => $this->tenant_id,
                'from_wallet_id' => $this->from_wallet_id,
                'to_wallet_id' => $this->to_wallet_id,
                'amount_bdt' => $this->amount_bdt,
                'status' => $this->status,
                'maker_id' => $this->maker_id,
                'checker_id' => $this->checker_id,
                'description' => $this->description,
                'created_at' => $this->created_at?->toISOString(),
                'approved_at' => $this->approvedAt()?->toISOString(),
            ],
        ];
    }

    /**
     * Get the approved at timestamp.
     */
    protected function approvedAt(): ?string
    {
        if ($this->status !== 'approved') {
            return null;
        }

        // If checker_id is set, we can infer it was approved when checker was set
        // In a full implementation, we'd have an approved_at column
        return null;
    }
}
