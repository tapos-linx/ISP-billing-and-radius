<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Phase 4: Network Sync Form Request
 *
 * Validates parameters for creating network synchronization events.
 */
class NetworkSyncRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('nas.manage') ?? false;
    }

    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'device_type' => ['required', 'string', 'in:olt,onu,nas,cpe'],
            'device_id' => ['required', 'string', 'max:64'],
            'sync_type' => ['required', 'string', 'in:provision,backup,config_push,firmware,discovery'],
            'payload' => ['sometimes', 'array'],
            'max_attempts' => ['sometimes', 'integer', 'min:1', 'max:10'],
        ];
    }

    public function messages(): array
    {
        return [
            'device_type.in' => 'Invalid device type.',
            'sync_type.in' => 'Invalid sync type.',
        ];
    }
}
