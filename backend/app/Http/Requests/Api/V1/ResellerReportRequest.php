<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Services\Rbac\RbacService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Phase 6: Reseller Report Form Request
 *
 * Validates parameters for reseller profitability and commission reports.
 */
class ResellerReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }

        return app(RbacService::class)->can($user, 'reports.reseller');
    }

    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'wallet_id' => ['sometimes', 'string', 'exists:reseller_wallets,wallet_id'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'period' => ['sometimes', 'string', 'in:month,quarter,year'],
        ];
    }

    public function messages(): array
    {
        return [
            'wallet_id.exists' => 'The reseller wallet was not found.',
            'to.after_or_equal' => 'The end date must be after or equal to the start date.',
        ];
    }
}
