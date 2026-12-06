<?php

namespace App\Http\Requests\WhatsApp;

use App\Enums\WhatsappSignupEvent;
use Illuminate\Foundation\Http\FormRequest;

class FinishSignupRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('session'))) {
            $this->merge([
                'session' => json_decode($this->input('session'), true) ?: [],
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string'],
            'session' => ['nullable', 'array'],
        ];
    }

    /**
     * Only an onboarding coming from the phone app has prior data to import. A
     * number registered directly on the Cloud API is born with no past.
     */
    public function isCoexistence(): bool
    {
        return WhatsappSignupEvent::tryFromValue($this->input('session.event'))?->isCoexistence() ?? false;
    }

    public function hasSignupSession(): bool
    {
        return is_array($this->input('session')) && $this->input('session') !== [];
    }

    /**
     * @return array<string, mixed>
     */
    public function sessionPayload(): array
    {
        return $this->input('session', []);
    }

    /**
     * The number the popup says it connected. Null falls back to the
     * controller's fallback, which uses the numbers read from the WABA.
     */
    public function phoneNumberId(): ?string
    {
        return $this->input('session.data.phone_number_id') ?? $this->input('session.phone_number_id');
    }
}
