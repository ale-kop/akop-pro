<?php

namespace App\Http\Requests\Organization;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class UpdateOrganizationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // `sometimes`, because the screen saves in independent pieces: the
            // logo picker submits on its own, and so does the inline name edit.
            // Demanding `name` on every save forced whoever only changed the
            // logo to carry a hidden copy of the name along — and a copy
            // rendered before an inline rename is a stale one, which would
            // quietly revert the rename on the next logo change. Absent means
            // untouched: `safe()->only()` skips what was not sent.
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'business_description' => ['nullable', 'string', 'max:2000'],
            'products_services' => ['nullable', 'string', 'max:2000'],
            // `image` on its own accepts svg, which is an executable document
            // served as an image — the explicit list closes that door.
            'avatar' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'remove_avatar' => ['nullable', 'boolean'],
            // How the bar above the home draws the organization. Independent
            // pieces like the rest of this form: absent means untouched.
            'show_brand_name' => ['sometimes', 'boolean'],
            'show_brand_mark' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Hiding both would leave a bar with nothing in it, and nothing to hover
     * to bring either back. Judged on the state the save would produce, so
     * hiding the name while the mark is already hidden is refused too.
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if (! $this->has('show_brand_name') && ! $this->has('show_brand_mark')) {
                    return;
                }

                $organization = $this->user()->organization;

                $name = $this->has('show_brand_name') ? $this->boolean('show_brand_name') : $organization->showsBrandName();
                $mark = $this->has('show_brand_mark') ? $this->boolean('show_brand_mark') : $organization->showsBrandMark();

                if (! $name && ! $mark) {
                    $validator->errors()->add('show_brand_name', 'Mantenha o nome ou o logo visível.');
                }
            },
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'nome da organização',
            'business_description' => 'sobre o negócio',
            'products_services' => 'produtos e serviços',
            'avatar' => 'imagem da organização',
        ];
    }
}
