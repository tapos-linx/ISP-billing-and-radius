<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Services\Rbac\RbacService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Phase 3: Notification Preference Form Request
 *
 * Validates parameters for setting subscriber notification preferences.
 */
class NotificationPreferenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }

        return app(RbacService::class)->can($user, 'subscribers.view');
    }

    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'subscriber_id' => ['required', 'string', 'exists:subscribers,subscriber_id'],
            'channel' => ['required', 'string', 'in:sms,email,whatsapp,push'],
            'enabled' => ['sometimes', 'boolean'],
            'priority' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'quiet_hours' => ['sometimes', 'array'],
            'quiet_hours.start' => ['sometimes', 'string', 'regex:/^([0-1]?[0-9]|2[0-3]):[0-5][0-9]$/'],
            'quiet_hours.end' => ['sometimes', 'string', 'regex:/^([0-1]?[0-9]|2[0-3]):[0-5][0-9]$/'],
            'quiet_hours.timezone' => ['sometimes', 'string'],
            'conditions' => ['sometimes', 'array'],
        ];
    }

    public function messages(): array
    {
        return [
            'channel.in' => 'The channel must be sms, email, whatsapp, or push.',
            'subscriber_id.exists' => 'The subscriber was not found.',
        ];
    }
}
