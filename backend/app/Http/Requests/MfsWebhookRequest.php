<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MfsWebhookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'trx_id' => ['required', 'string', 'max:128'],
            'invoice_id' => ['required', 'uuid'],
            'subscriber_id' => ['required', 'uuid'],
            'amount_bdt' => ['required', 'numeric', 'min:1'],
        ];
    }
}
