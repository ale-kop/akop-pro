<?php

namespace App\Actions\Auth;

use App\Mail\PasswordSetupLink;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/**
 * Mails somebody who signs in from their handset the link that sets their first
 * password.
 *
 * A password is optional now and is what the hardened mode (password *and*
 * handset) needs. It is still chosen the one way the invitation flow already
 * allows — a signed link to an inbox the account proved — so this adds no new
 * way to set a password, only a new moment to ask for the link. The link is
 * the invitation's (`invitation.create`), which sits outside `guest` and so
 * works from the browser the person is already signed in on; the reset link is
 * `guest` and would bounce them.
 *
 * It used to share the link with the e-mailed team invitation, retired once no
 * member was waiting on one; the link and its route stay, serving this.
 *
 * It sets a password without asking for a current one, which is why it is
 * refused to an account that has one: there it would be a way around "Alterar
 * senha", which asks.
 */
class SendPasswordSetupLink
{
    /**
     * A week. Long enough that a mail read on Monday still works on Friday,
     * short enough that a forwarded thread does not stay a way in forever.
     */
    public const EXPIRES_IN_DAYS = 7;

    /**
     * @return string the address it went to
     */
    public function handle(User $user): string
    {
        if ($user->hasPassword()) {
            throw ValidationException::withMessages([
                'password' => 'Você já tem uma senha. Para trocá-la, use "Alterar senha".',
            ]);
        }

        if ($user->mailableAddress() === null) {
            throw ValidationException::withMessages([
                'password' => 'Confirme um e-mail antes — o link para criar a senha vai para ele.',
            ]);
        }

        Mail::to($user->mailableAddress())->queue(new PasswordSetupLink(
            user: $user,
            url: self::url($user),
            expiresInDays: self::EXPIRES_IN_DAYS,
        ));

        return $user->mailableAddress();
    }

    /**
     * The signed link that lets one person set one password, once — the
     * signature is the whole authorization (`invitation.create`).
     */
    public static function url(User $user): string
    {
        return URL::temporarySignedRoute(
            'invitation.create',
            now()->addDays(self::EXPIRES_IN_DAYS),
            ['user' => $user->getKey()],
        );
    }
}
