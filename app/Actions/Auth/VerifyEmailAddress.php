<?php

namespace App\Actions\Auth;

use App\Mail\EmailAddressChanged;
use App\Mail\EmailVerificationCode;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Puts an address on an account, once its inbox has proved it.
 *
 * An address counts only once it is verified (`User::mailableAddress()`), so
 * adding or changing one goes through a code mailed to it. Until the code comes
 * back, the address waits in `pending_email` and is used for nothing — and the
 * account keeps the address it had: `email` is what signs in with a password
 * and what recovery mails, so a typo written there would take both at once.
 *
 * The code is confirmed **only from inside the account** (`profile.email.confirm`),
 * never on a public page. Somebody who can make a code arrive in their own inbox
 * — an administrator who typed their address onto a member, say — must not be
 * able to finish the verification without that member's session; otherwise the
 * code would be a way to point somebody else's recovery at your inbox.
 *
 * Its expiry is a plain code lifetime. It used to be a deadline on the account,
 * after which the assistant stopped answering a WhatsApp sign-up; an optional
 * field must not be able to switch the product off.
 */
class VerifyEmailAddress
{
    public const CODE_LENGTH = 6;

    public const CODE_TTL_MINUTES = 30;

    /** Same unambiguous alphabet as the WhatsApp codes: no O/0/I/1/S/5. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRTUVWXYZ2346789';

    /**
     * Mails a code to the address the person wants on the account. Asking
     * again replaces the code, and the address with it: only the latest one
     * shown on screen is the one that works.
     */
    public function request(User $user, string $address): void
    {
        $code = $this->generateCode();

        $user->forceFill([
            'pending_email' => $address,
            'email_confirmation_code' => $code,
            'email_confirmation_expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES),
        ])->save();

        // To the address itself, which nobody has proved yet: that is the
        // point of the mail. One of the sends `MailRecipientContractTest` excuses.
        Mail::to($address)->queue(new EmailVerificationCode(
            name: $user->name,
            code: $code,
            expiresInMinutes: self::CODE_TTL_MINUTES,
        ));
    }

    /**
     * The address waiting for its code, while the code is still alive.
     */
    public function pending(User $user): ?string
    {
        return filled($user->pending_email) && $user->email_confirmation_expires_at?->isFuture()
            ? $user->pending_email
            : null;
    }

    /**
     * @return bool whether the code matched a live request
     *
     * @throws ValidationException when the address went to another account
     *                             while the code was on its way
     */
    public function confirm(User $user, string $code): bool
    {
        $address = $this->pending($user);

        if ($address === null || ! hash_equals((string) $user->email_confirmation_code, Str::upper(trim($code)))) {
            return false;
        }

        $previous = $user->mailableAddress();

        // Told to whoever proved the inbox and nobody else: the person reading
        // this typed the code that arrived there, so the address is theirs.
        if ($this->takenByAnotherAccount($user, $address)) {
            $this->taken($user);
        }

        try {
            // A transaction of its own so that, nested in a caller's, a
            // collision rolls back to a savepoint instead of aborting the
            // whole thing — Postgres refuses every statement after a failed one.
            DB::transaction(fn () => $user->forceFill([
                'email' => $address,
                'email_verified_at' => now(),
                'pending_email' => null,
                'email_confirmation_code' => null,
                'email_confirmation_expires_at' => null,
            ])->save());
        } catch (UniqueConstraintViolationException $e) {
            // The race the check above cannot close by itself.
            if ($e->index !== 'users_email_unique') {
                throw $e;
            }

            $this->taken($user->refresh());
        }

        // Recovery just moved to another inbox. Tell the one it left — free,
        // and the only signal the owner gets if somebody holding their phone is
        // quietly moving recovery to an inbox of their own. The other excused
        // send: this address is the one being let go.
        if ($previous !== null && $previous !== $address) {
            Mail::to($previous)->queue(new EmailAddressChanged(
                name: $user->name,
                previousAddress: $previous,
                newAddress: $address,
            ));
        }

        return true;
    }

    /**
     * Marks the address already on the account as verified, however it got
     * proven — opening the signed password link proves the inbox it was mailed
     * to (`InvitationController::store()`).
     *
     * Leaves a pending change alone: that one is about a different address,
     * and it still needs its own code.
     */
    public function markConfirmed(User $user): void
    {
        if ($user->email_verified_at !== null || blank($user->email)) {
            return;
        }

        $user->forceFill(['email_verified_at' => now()])->save();
    }

    private function takenByAnotherAccount(User $user, string $address): bool
    {
        // `withTrashed()` because the unique index does not care about
        // `deleted_at` either — `RemoveMember` parks a removed address instead
        // of freeing it, so this only ever finds a live claim or a parked one.
        return User::withoutGlobalScope('organization')
            ->withTrashed()
            ->whereKeyNot($user->getKey())
            ->whereRaw('LOWER(email) = ?', [Str::lower($address)])
            ->exists();
    }

    /**
     * Drops the request on the way out: an address another account holds can
     * never be confirmed here, and leaving it pending would keep asking for a
     * code that cannot work.
     */
    private function taken(User $user): never
    {
        $user->forceFill([
            'pending_email' => null,
            'email_confirmation_code' => null,
            'email_confirmation_expires_at' => null,
        ])->save();

        throw ValidationException::withMessages([
            'code' => 'Esse e-mail já está em outra conta do AKOP Pro.',
        ]);
    }

    private function generateCode(): string
    {
        return collect(range(1, self::CODE_LENGTH))
            ->map(fn () => self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)])
            ->implode('');
    }
}
