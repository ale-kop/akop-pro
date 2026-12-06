<?php

namespace App\Http\Requests\ConversationShares;

use App\Services\Customers\ConversationSharing;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The rows a preview showed, each with the hash of its words as shown —
 * `ConversationSharing::issue()` keeps only those that still match, so what a
 * link holds is what the owner saw. Nothing here is trusted beyond its shape:
 * an id the owner does not own is simply not among the rows issuing reads.
 */
class StoreConversationShareRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'max:'.ConversationSharing::MAX_MESSAGES],
            'items.*.id' => ['required', 'integer', 'distinct'],
            'items.*.hash' => ['required', 'string', 'size:64'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required' => 'Veja a prévia antes de gerar o link.',
            'items.max' => 'São mais de '.ConversationSharing::MAX_MESSAGES.' mensagens. Escolha um período menor.',
        ];
    }
}
