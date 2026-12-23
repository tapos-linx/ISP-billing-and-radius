<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Services\Rbac\RbacService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Phase 3: Notification Template Form Request
 *
 * Validates parameters for creating/updating notification templates.
 */
class NotificationTemplateRequest extends FormRequest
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
            'channel' => ['required', 'string', 'in:sms,email,whatsapp,push'],
            'code' => ['required', 'string', 'max:64', 'alpha_dash'],
            'subject' => ['sometimes', 'string', 'max:255'],
            'body' => ['required', 'string', 'min:1'],
            'variables' => ['sometimes', 'array'],
            'variables.*' => ['string'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'channel.in' => 'The channel must be sms, email, whatsapp, or push.',
            'code.alpha_dash' => 'The template code may only contain letters, numbers, dashes, and underscores.',
            'body.required' => 'The template body is required.',
        ];
    }
}
