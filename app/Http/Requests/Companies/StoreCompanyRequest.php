<?php

namespace App\Http\Requests\Companies;

/**
 * Creating a company from `/empresas`.
 *
 * The form is a name and nothing else. The CNPJ is filled in later, inline, on
 * the company's own page: somebody adding a company is usually mid-call and
 * does not have the registration in front of them, and a second required field
 * there is how the company ends up not being created at all.
 */
class StoreCompanyRequest extends CompanyRequest
{
    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:255',
                $this->nameIsNotTaken(),
            ],
        ];
    }
}
