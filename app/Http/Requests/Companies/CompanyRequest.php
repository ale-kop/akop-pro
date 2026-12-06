<?php

namespace App\Http\Requests\Companies;

use App\Actions\Companies\AttachCustomerToCompany;
use App\Models\Company;
use App\Support\Cnpj;
use App\Support\Search\Unaccented;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * What both writing verbs on a company share.
 *
 * The two rules below are the whole reason this base exists rather than two
 * independent requests: a name that is unique on create and free-for-all on
 * update is a name the second edit duplicates, and the duplicate is what
 * {@see AttachCustomerToCompany::byName()} would then have to choose between
 * when a salesperson creates that name from a customer's picker.
 */
abstract class CompanyRequest extends FormRequest
{
    /**
     * Normalizes before validating, never after.
     *
     * The uniqueness checks below compare against what will actually be stored,
     * so the value has to be in its stored shape by the time they run — the
     * same ordering `UpdateCustomerRequest` uses for a WhatsApp number.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('name')) {
            $this->merge(['name' => trim((string) $this->input('name'))]);
        }

        if ($this->has('cnpj')) {
            $typed = (string) $this->input('cnpj');

            // Blank clears the column. Anything else is formatted if it is
            // whole and left exactly as typed if it is not, so the shape rule
            // below reports on what the person wrote rather than on a string
            // this method invented out of it.
            $this->merge([
                'cnpj' => blank($typed) ? null : (Cnpj::format($typed) ?? $typed),
            ]);
        }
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

    /**
     * Two companies with the same name is the failure the whole feature turns
     * on: the picker on the customer screen lists them by name, so a duplicate
     * makes half the clients land on one row and half on the other, with both
     * reading correctly on screen.
     *
     * Folded the same way on both sides — "Construtora Aracê" and "construtora
     * arace" are the same company to everybody except a raw `=`.
     */
    protected function nameIsNotTaken(?Company $except = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($except) {
            $query = Company::query();

            if ($except?->exists) {
                $query->whereKeyNot($except->getKey());
            }

            if (Unaccented::equals($query, 'name', (string) $value)->exists()) {
                $fail('Já existe uma empresa com esse nome.');
            }
        };
    }

    /**
     * A CNPJ identifies exactly one company, so a second row carrying it is
     * either a duplicate of the first or a typo in one of the two.
     */
    protected function cnpjIsNotTaken(?Company $except = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($except) {
            $query = Company::query()->where('cnpj', $value);

            if ($except?->exists) {
                $query->whereKeyNot($except->getKey());
            }

            if ($query->exists()) {
                $fail('Já existe uma empresa com esse CNPJ.');
            }
        };
    }

    protected function cnpjIsWellFormed(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (! Cnpj::isWellFormed($value)) {
                $fail('Informe um CNPJ completo — ex.: 12.345.678/0001-90.');
            }
        };
    }
}
