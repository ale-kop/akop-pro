<?php

namespace App\Http\Requests\WhatsApp;

use Illuminate\Foundation\Http\FormRequest;

class SendMessageRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'to' => ['required', 'string', 'regex:/^\+?[0-9\s()\-]{10,20}$/'],
            'body' => ['required', 'string', 'max:4096'],
        ];
    }

    public function messages(): array
    {
        return [
            'to.regex' => 'Informe o número no formato internacional, ex.: +55 20 98888-0001.',
        ];
    }

    public function attributes(): array
    {
        return [
            'to' => 'destinatário',
            'body' => 'mensagem',
        ];
    }
}
