<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ExportSubscribersRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'format' => ['nullable', 'string', 'in:csv,xlsx'],
            'filters' => ['nullable', 'array'],
            'filters.status' => ['nullable', 'string', 'in:active,inactive,suspended,pending,expired,grace,vacation'],
            'filters.zone_id' => ['nullable', 'integer', 'exists:zones,zone_id'],
            'filters.subzone_id' => ['nullable', 'integer', 'exists:subzones,subzone_id'],
            'filters.branch_id' => ['nullable', 'integer', 'exists:branches,branch_id'],
            'filters.tariff_id' => ['nullable', 'integer', 'exists:tariffs,tariff_id'],
            'filters.search' => ['nullable', 'string', 'max:255'],
            'filters.created_from' => ['nullable', 'date'],
            'filters.created_to' => ['nullable', 'date'],
            'filters.expires_from' => ['nullable', 'date'],
            'filters.expires_to' => ['nullable', 'date'],
        ];
    }
}
