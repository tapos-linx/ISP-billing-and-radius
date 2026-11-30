<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSubscriberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'bandwidth_profile' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'string', 'in:active,suspended,expired'],
        ];
    }
}
