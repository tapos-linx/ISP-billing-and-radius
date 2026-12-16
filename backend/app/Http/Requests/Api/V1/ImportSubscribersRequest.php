<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Phase 5: Bulk Subscriber Import Form Request
 *
 * Validates parameters for starting a bulk subscriber import.
 */
class ImportSubscribersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('subscribers.create') ?? false;
    }

    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:csv,xlsx,xls', 'max:10240'], // 10MB
            'migration_mode' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'An import file is required.',
            'file.mimes' => 'The import file must be CSV or Excel.',
            'file.max' => 'The import file may not exceed 10MB.',
        ];
    }
}
