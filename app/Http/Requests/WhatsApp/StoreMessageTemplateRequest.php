<?php

namespace App\Http\Requests\WhatsApp;

use Illuminate\Foundation\Http\FormRequest;

class StoreMessageTemplateRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // Meta only accepts lowercase letters, digits and underscores in the name.
            'name' => ['required', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'language' => ['required', 'string', 'max:10'],
            'category' => ['required', 'string', 'in:UTILITY,MARKETING,AUTHENTICATION'],
            'body' => ['required', 'string', 'max:1024'],
            'footer' => ['nullable', 'string', 'max:60'],
            'example' => ['nullable', 'string', 'max:512'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.regex' => 'O nome do modelo aceita apenas letras minúsculas, números e underscore.',
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'nome',
            'language' => 'idioma',
            'category' => 'categoria',
            'body' => 'corpo',
            'footer' => 'rodapé',
            'example' => 'exemplos',
        ];
    }
}
