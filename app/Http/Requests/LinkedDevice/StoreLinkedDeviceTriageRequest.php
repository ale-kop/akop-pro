<?php

namespace App\Http\Requests\LinkedDevice;

use Illuminate\Foundation\Http\FormRequest;

class StoreLinkedDeviceTriageRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // Nothing ticked is a real answer: every chat is a customer.
            'personal' => ['nullable', 'array'],
            'personal.*' => ['string', 'regex:/^\d{8,15}$/'],
        ];
    }
}
