<?php

namespace App\Http\Requests\FollowUp;

use App\Enums\FollowUpAction;
use App\Enums\FollowUpSignal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * One answer to a question on the home. The action is in the URL (an enum
 * binding); what it answers is in the body.
 */
class AnswerFollowUpRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'signal' => ['required', Rule::enum(FollowUpSignal::class)],
            'subject_id' => ['required', 'integer'],
            // The card to show next — the customer whose question followed this
            // one. Only a hint: absent or gone, the queue starts from the top.
            'next' => ['nullable', 'integer'],
        ];
    }

    /**
     * Each question offers three answers and accepts no others. A button is
     * not a permission: without this, "não fechou — encerrar" could be posted
     * against a promise, or "remarcar" against a deal.
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $signal = FollowUpSignal::tryFrom((string) $this->input('signal'));
                $action = $this->route('action');

                if ($signal && $action instanceof FollowUpAction && ! $signal->accepts($action)) {
                    $validator->errors()->add('signal', 'Essa resposta não vale para essa pergunta.');
                }
            },
        ];
    }

    public function signal(): FollowUpSignal
    {
        return FollowUpSignal::from($this->validated('signal'));
    }
}
