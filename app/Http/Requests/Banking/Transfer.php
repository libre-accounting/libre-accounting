<?php

namespace App\Http\Requests\Banking;

use App\Abstracts\Http\FormRequest;

class Transfer extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'from_account_id' => 'required|integer',
            'to_account_id' => 'required|integer',
            'amount' => 'required|amount',
            'transferred_at' => 'required|date_format:Y-m-d',
            /**
             * A payment method code, such as `offline-payments.cash.1`. The company's codes are in the `offline-payments.methods` setting.
             */
            'payment_method' => 'required|string',
        ];
    }
}
