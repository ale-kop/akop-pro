<?php

namespace App\Http\Requests;

use App\Models\Customer;
use App\Support\WhatsApp\PhoneNumber;
use App\Support\WhatsApp\ReservedNumbers;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Editing a customer's registration data from the profile page or the preview
 * panel.
 *
 * Every field arrives on its own — each `x-forms.inline-edit` is a form with a
 * single input — so every rule is `sometimes`: a request carrying only `email`
 * must not fail because `name` is absent, and must not blank out what it did
 * not send.
 */
class UpdateCustomerRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'job_title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'linkedin_url' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],

            // Not free text like `phone`: this column is the key the webhook
            // resolves an inbound message against (RecordWhatsAppEvent::customer),
            // so it is stored in one shape and answers to one owner.
            'whatsapp_number' => [
                'sometimes',
                'nullable',
                'string',
                'regex:/^\d{10,15}$/',
                $this->numberIsNotReserved(...),
                $this->numberBelongsToNobodyElse(...),
            ],

            // The company is deliberately not here. It is a row rather than a
            // string — shared with every other customer who works there — so it
            // is chosen from the picker (`CustomerCompanyController`) and never
            // typed over this endpoint, where a slip would have created one.
        ];
    }

    /**
     * Normalizes before validating, not after.
     *
     * `PhoneNumber::normalize()` is what the webhook writes with, and a number
     * typed as "+55 20 98123-4567" stored verbatim is a customer whose next
     * message opens a second record. Doing it here also means the uniqueness
     * check below compares the value that will actually be saved.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('whatsapp_number')) {
            $this->merge([
                'whatsapp_number' => PhoneNumber::normalize($this->input('whatsapp_number')) ?: null,
            ]);
        }

        foreach (['job_title', 'email', 'phone', 'linkedin_url', 'notes'] as $field) {
            if ($this->has($field) && blank($this->input($field))) {
                $this->merge([$field => null]);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'O nome não pode ficar em branco.',
            'email.email' => 'Informe um e-mail válido.',
            'whatsapp_number.regex' => 'Informe o número com DDI e DDD, só dígitos — ex.: 5520999998888.',
        ];
    }

    /**
     * The assistant, a colleague's handset, another number of the organization
     * — the same guard `RecordWhatsAppEvent` applies on the way in, applied
     * here so it cannot be walked around by typing the number into the field.
     *
     * The message comes from the case, not from this rule: "reserved number"
     * explains none of the three to whoever just typed one.
     */
    private function numberIsNotReserved(string $attribute, mixed $value, Closure $fail): void
    {
        $reserved = ReservedNumbers::matching($value);

        if ($reserved) {
            $fail($reserved->message());
        }
    }

    /**
     * Two customers on the same line is the failure this whole field exists to
     * avoid: the webhook takes the first row it finds, so the conversation
     * lands on one record and the salesperson reads the other.
     *
     * Scoped by the tenant already — `Customer` carries the global scope, and
     * the RLS policy answers for the query underneath it.
     */
    private function numberBelongsToNobodyElse(string $attribute, mixed $value, Closure $fail): void
    {
        $taken = Customer::query()
            ->whereKeyNot($this->route('customer')->getKey())
            ->whereIn('whatsapp_number', PhoneNumber::variants($value))
            ->exists();

        if ($taken) {
            $fail('Outro cliente já está cadastrado com este número de WhatsApp.');
        }
    }
}
