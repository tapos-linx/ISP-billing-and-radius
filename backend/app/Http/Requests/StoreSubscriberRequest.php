<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreSubscriberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'max:64'],
            'password' => ['required', 'string', 'min:6'],
            'bandwidth_profile' => ['nullable', 'string', 'max:64'],
            'mac_address' => ['nullable', 'string', 'max:17'],
            'vlan_id' => ['nullable', 'integer'],
        ];
    }
}
