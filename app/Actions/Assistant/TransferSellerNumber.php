<?php

namespace App\Actions\Assistant;

use App\Jobs\SendAccessNotice;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * `PAREAR`, from a number that already signs in to another account.
 *
 * A pairing code says which account wants a number; the message says the sender
 * holds the handset. Neither says the sender knows what the code does. Somebody
 * persuaded to forward "PAREAR ABC234" would hand their number to whoever made
 * the code: their own account loses it and, inside one organization, the
 * business line on that handset changes owner, who then reads what arrives on
 * it. So the number does not move on the code alone: the handset is asked, with
 * both accounts named, and `TRANSFERIR` answers.
 *
 * A number with no account is not asked. It has nothing to lose, and that is
 * the ordinary pairing.
 */
class TransferSellerNumber
{
    /**
     * The act, not a yes: "confirmar" already confirms a draft
     * (`HandleAssistantCommand::AFFIRMATIONS`), and somebody told by a stranger
     * to answer should have to write what they are doing.
     */
    public const KEYWORD = 'TRANSFERIR';

    public const PENDING_TTL_MINUTES = 10;

    /** Every question is a billed message. Silent past it, and nothing is held. */
    private const QUESTIONS_PER_HOUR = 5;

    private const NAME_LENGTH = 40;

    public function __construct(
        private readonly PairSellerNumber $pairing,
    ) {}

    public static function confirms(string $message): bool
    {
        return preg_match('/^\s*'.self::KEYWORD.'\s*$/iu', $message) === 1;
    }

    /**
     * Holds the request and asks. Held only when the question goes out, so what
     * `TRANSFERIR` answers is always something the person was asked.
     */
    public function ask(User $holder, User $claimant, string $code): void
    {
        $allowed = RateLimiter::attempt(
            'number-transfer-question:'.$holder->getKey(),
            self::QUESTIONS_PER_HOUR,
            fn () => true,
            decaySeconds: 3600,
        );

        if ($allowed === false) {
            return;
        }

        Cache::put(self::pendingKey($holder), [
            'code' => $code,
            'claimant_id' => $claimant->getKey(),
        ], now()->addMinutes(self::PENDING_TTL_MINUTES));

        $this->say($holder, $this->question($holder, $claimant));
    }

    /**
     * Whether `TRANSFERIR` means anything for this person right now. When it
     * does not, it is ordinary text and takes the ordinary path.
     */
    public function isPending(User $holder): bool
    {
        return Cache::has(self::pendingKey($holder));
    }

    /**
     * Carries the request out. The code is read again rather than trusted from
     * the question: one replaced or expired in between must not still work.
     *
     * @return User|null the account the number belongs to now, or null when
     *                   nothing moved
     */
    public function handle(User $holder, string $from): ?User
    {
        $pending = Cache::pull(self::pendingKey($holder));

        if (! is_array($pending)) {
            return null;
        }

        $claimant = $this->pairing->claimant($pending['code']);

        if ($claimant?->getKey() !== $pending['claimant_id']) {
            $this->say($holder, 'Esse código não vale mais, e nada mudou na sua conta. Para transferir o número, gere outro código no site.');

            return null;
        }

        return $this->pairing->claim($pending['code'], $from);
    }

    private function question(User $holder, User $claimant): string
    {
        $onlyWayIn = $holder->hasWayInWithoutHandset()
            ? ''
            : ' Ele é a única forma de entrar na sua conta: sem ele, você perde o acesso a ela.';

        return 'Este número já é da conta de '.$this->account($holder).'. '
            .'O código que você mandou é de outra conta: '.$this->account($claimant).".\n\n"
            .'Transferir tira o número da sua conta e passa para a outra.'.$onlyWayIn."\n\n"
            ."Alguém te pediu para mandar esse código? Não responda: é assim que tentam tomar o seu número.\n\n"
            .'Se a outra conta é sua, responda *'.self::KEYWORD.'*.';
    }

    private function account(User $user): string
    {
        $organization = Tenancy::runFor(
            $user->organization_id,
            fn () => Organization::find($user->organization_id)?->name,
        );

        return '*'.self::plain($user->name).'*'.(filled($organization) ? ' (*'.self::plain($organization).'*)' : '');
    }

    /**
     * The other account's names were written by whoever made the code, and they
     * are read here in a message from AKOP Pro. One short line with no
     * formatting, so a name cannot pass for a sentence of ours.
     */
    private static function plain(string $name): string
    {
        return Str::limit(Str::squish(str_replace(['*', '_', '~', '`'], '', $name)), self::NAME_LENGTH);
    }

    private function say(User $holder, string $text): void
    {
        SendAccessNotice::dispatch($holder->organization_id, $holder->getKey(), $text);
    }

    private static function pendingKey(User $holder): string
    {
        return 'number-transfer:'.$holder->getKey();
    }
}
