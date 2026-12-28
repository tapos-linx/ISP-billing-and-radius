<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Tenant\PreAuthTenantResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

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

    /**
     * Additional validation after basic rules pass.
     * Validates that invoice_id belongs to subscriber_id.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $invoiceId = $this->input('invoice_id');
            $subscriberId = $this->input('subscriber_id');

            if ($invoiceId && $subscriberId) {
                $exists = PreAuthTenantResolver::resolveByInvoiceAndSubscriber(
                    (string) $invoiceId,
                    (string) $subscriberId
                ) !== null;

                if (! $exists) {
                    $validator->errors()->add(
                        'invoice_id',
                        'Invoice does not belong to the specified subscriber.'
                    );
                }
            }
        });
    }
}
