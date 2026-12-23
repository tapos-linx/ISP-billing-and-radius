<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Services\Rbac\RbacService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Phase 7: Subscriber Search Form Request
 *
 * Validates search parameters for multi-field customer search.
 *
 * @version 1.0
 */
class SubscriberSearchRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }

        return app(RbacService::class)->can($user, 'subscribers.view');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'ip_address' => ['sometimes', 'string', 'ip'],
            'mac_address' => ['sometimes', 'string', 'max:17'],
            'onu_serial' => ['sometimes', 'string', 'max:64'],
            'olt_id' => ['sometimes', 'integer', 'exists:olts,olt_id'],
            'zone_id' => ['sometimes', 'integer', 'exists:zones,zone_id'],
            'subzone_id' => ['sometimes', 'integer', 'exists:subzones,subzone_id'],
            'branch_id' => ['sometimes', 'integer', 'exists:branches,branch_id'],
            'username' => ['sometimes', 'string', 'min:1', 'max:64'],
        ];
    }

    /**
     * Get the error messages for the defined validation rules.
     */
    public function messages(): array
    {
        return [
            'ip_address.ip' => 'The IP address must be a valid IP address.',
            'mac_address.max' => 'The MAC address may not be greater than 17 characters.',
            'olt_id.exists' => 'The OLT not found.',
            'zone_id.exists' => 'The zone not found.',
            'subzone_id.exists' => 'The subzone not found.',
            'branch_id.exists' => 'The branch not found.',
        ];
    }
}
