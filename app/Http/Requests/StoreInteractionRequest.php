<?php

namespace App\Http\Requests;

use App\Enums\InteractionType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreInteractionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // `loggable()` and not the whole enum: a WhatsApp interaction is a
            // message that went through Meta, and one typed by hand would draw
            // a delivery receipt for a send that never happened.
            'type' => ['required', Rule::enum(InteractionType::class)->only(InteractionType::loggable())],
            'content' => ['required', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'content.required' => 'Escreva o que aconteceu.',
        ];
    }
}
