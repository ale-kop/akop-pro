<?php

namespace App\Http\Requests;

use App\Actions\Assistant\PairSellerNumber;
use App\Http\Requests\Concerns\ConfirmsCurrentPassword;
use Illuminate\Foundation\Http\FormRequest;

class StoreWhatsappPairingRequest extends FormRequest
{
    use ConfirmsCurrentPassword;

    /**
     * "Gerar outro código" does not ask again: the code it replaces took the
     * password, and whoever is at this screen can already read that one.
     */
    public function rules(): array
    {
        return $this->currentPasswordRules(needed: ! PairSellerNumber::hasLiveCode($this->route('user')));
    }
}
