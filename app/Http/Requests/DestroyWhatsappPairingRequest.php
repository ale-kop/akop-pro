<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ConfirmsCurrentPassword;
use Illuminate\Foundation\Http\FormRequest;

class DestroyWhatsappPairingRequest extends FormRequest
{
    use ConfirmsCurrentPassword;

    public function rules(): array
    {
        return $this->currentPasswordRules();
    }
}
