<?php

namespace App\Http\Requests;

use App\Actions\Companies\AttachCustomerToCompany;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Creating a company from a customer's picker, in the one place on that screen
 * that may create one.
 *
 * Deliberately *not* `Companies\StoreCompanyRequest`, whose duplicate-name rule
 * answers 422. Here the name arrives from a list that has already been searched
 * with it, so a name that turns out to be taken means the folding in the
 * browser and the folding in the database disagreed about a hyphen — and the
 * person's intent ("put this customer at Acme") is satisfiable either way.
 * {@see AttachCustomerToCompany::byName()} attaches to
 * the row that already exists and the response says which of the two happened,
 * instead of refusing a name whose owner is on the screen behind the modal.
 */
class StoreCustomerCompanyRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // `max` matches `companies.name`: a name too long to store is one
            // the resolver would create a truncated duplicate of.
            'name' => ['required', 'string', 'max:255'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['name' => trim((string) $this->input('name'))]);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'O nome não pode ficar em branco.',
        ];
    }
}
