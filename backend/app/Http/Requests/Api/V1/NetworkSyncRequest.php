<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Services\Rbac\RbacService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Phase 4: Network Sync Form Request
 *
 * Validates parameters for network synchronization requests.
 */
class NetworkSyncRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }

        return app(RbacService::class)->can($user, 'nas.view');
    }

    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'device_id' => ['required', 'string'],
            'device_type' => ['required', 'string', 'in:mikrotik,olt'],
            'sync_type' => ['required', 'string', 'in:state_sync,configuration,ont_data,alarms'],
            'raw_data' => ['sometimes', 'array'],
            'tenant_id' => ['sometimes', 'integer', 'exists:tenants,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'device_type.in' => 'Device type must be mikrotik or olt.',
            'sync_type.in' => 'Sync type must be state_sync, configuration, ont_data, or alarms.',
            'device_id.required' => 'Device ID is required.',
        ];
    }
}
