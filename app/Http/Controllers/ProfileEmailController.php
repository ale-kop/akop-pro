<?php

namespace App\Http\Controllers;

use App\Actions\Auth\VerifyEmailAddress;
use App\Http\Requests\ConfirmEmailRequest;
use App\Http\Requests\UpdateEmailRequest;
use App\Models\User;
use App\View\Components\Profile\EmailAddress;
use Illuminate\Validation\ValidationException;

/**
 * The account's own e-mail, which changes only through a code mailed to the
 * new address — see `VerifyEmailAddress`.
 *
 * `UserPolicy::update()` is self-only on both actions, and the code is
 * confirmed nowhere else: an address put on an account by anybody but its owner
 * stays unverified, and an unverified address receives nothing.
 */
class ProfileEmailController extends Controller
{
    public function __construct(
        private readonly VerifyEmailAddress $verifyEmail,
    ) {}

    public function update(UpdateEmailRequest $request, User $user)
    {
        $this->authorize('update', $user);

        $address = $request->validated('email');

        if ($address === $user->mailableAddress()) {
            throw ValidationException::withMessages([
                'email' => 'Esse já é o e-mail confirmado da sua conta.',
            ]);
        }

        $this->verifyEmail->request($user, $address);

        return response()->json([
            'message' => 'Enviamos um código para '.$address.'. Digite-o aqui para confirmar.',
            'type' => 'success',
            // The inline edit would otherwise go on showing what was typed,
            // which is not the account's address until the code comes back.
            'inlineValue' => (string) $user->email,
            'updatableSlots' => [EmailAddress::slot($user)],
        ]);
    }

    public function confirm(ConfirmEmailRequest $request, User $user)
    {
        $this->authorize('update', $user);

        if (! $this->verifyEmail->confirm($user, $request->validated('code'))) {
            throw ValidationException::withMessages([
                'code' => 'Código inválido ou expirado. Confira o e-mail ou peça outro código.',
            ]);
        }

        return response()->json([
            'message' => 'E-mail confirmado.',
            'type' => 'success',
            'updatableSlots' => [EmailAddress::slot($user)],
        ]);
    }
}
