<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ProfileUpdateRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // `sometimes` because the account modal saves the name and the
            // avatar as independent inline edits, each posting only its own
            // field — `required` still holds whenever the field is actually
            // part of the request. The e-mail is not here: it changes only
            // through a code (`profile.email.update`), and this request
            // carrying it would be a way around that.
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            // `image` on its own accepts svg, which is an executable document
            // served as an image — the explicit list closes that door.
            'avatar' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'remove_avatar' => ['nullable', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return [
            'avatar' => 'imagem de perfil',
        ];
    }
}
