<?php

namespace App\Http\Requests\ConversationShares;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The period a line's owner wants to share. Bounded by a count rather than by
 * a span (`ConversationSharing::MAX_MESSAGES`): a quiet month and a busy
 * afternoon are the same size of link.
 */
class PreviewConversationShareRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d'],
            'until' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'from.required' => 'Escolha o primeiro dia.',
            'until.required' => 'Escolha o último dia.',
            'until.after_or_equal' => 'O último dia vem depois do primeiro.',
        ];
    }
}
