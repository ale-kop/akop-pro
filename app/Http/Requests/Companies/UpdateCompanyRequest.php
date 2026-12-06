<?php

namespace App\Http\Requests\Companies;

use App\Models\Company;

/**
 * Editing a company from its own page, one field at a time.
 *
 * Every field arrives on its own — each `x-forms.inline-edit` is a form with a
 * single input — so every rule is `sometimes`: a request carrying only `cnpj`
 * must not fail because `name` is absent, and must not blank out what it did
 * not send. Same shape as `UpdateCustomerRequest`, for the same reason.
 */
class UpdateCompanyRequest extends CompanyRequest
{
    public function rules(): array
    {
        return [
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                $this->nameIsNotTaken($this->company()),
            ],

            'cnpj' => [
                'sometimes',
                'nullable',
                'string',
                'max:18',
                $this->cnpjIsWellFormed(),
                $this->cnpjIsNotTaken($this->company()),
            ],
        ];
    }

    /**
     * The row being edited, excluded from both uniqueness checks — without it
     * saving a company's own name back on to itself reports a duplicate of
     * itself.
     */
    private function company(): ?Company
    {
        $company = $this->route('company');

        return $company instanceof Company ? $company : null;
    }
}
