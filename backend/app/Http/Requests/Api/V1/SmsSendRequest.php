<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Services\Rbac\RbacService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Phase 2: SMS Send Form Request
 *
 * Validates parameters for sending SMS messages.
 *
 * @version 1.0
 */
class SmsSendRequest extends FormRequest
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
            'phone_number' => ['required', 'string', 'regex:/^[\+]?[0-9]{1,3}[-]?[0-9]{6,14}$/'],
            'message' => ['required', 'string', 'min:1', 'max:1600'],
            'subscriber_id' => ['sometimes', 'integer', 'exists:subscribers,subscriber_id'],
            'template_id' => ['sometimes', 'string', 'max:32'],
            'priority' => ['sometimes', 'in:normal,high,urgent'],
        ];
    }

    /**
     * Get the error messages for the defined validation rules.
     */
    public function messages(): array
    {
        return [
            'phone_number.regex' => 'The phone number format is invalid.',
            'message.min' => 'The message must be at least 1 character.',
            'message.max' => 'The message may not be greater than 1600 characters.',
        ];
    }
}
