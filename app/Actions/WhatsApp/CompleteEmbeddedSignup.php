<?php

namespace App\Actions\WhatsApp;

use App\Jobs\ImportWhatsAppBusinessAppData;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Support\Collection;

/**
 * Everything that happens after Meta's popup hands back a code.
 *
 * Called by `EmbeddedSignupController::finish()`, which renews a line already
 * connected through Coexistence — a new number connects through the direct connection. What
 * lives here is what no caller may vary: the LGPD gate, the token exchange,
 * and which numbers get an import request inside Meta's 24-hour window.
 *
 * A second copy of the import fan-out in particular would be the expensive kind
 * of drift. It is the one piece here with no second chance: the window is 24h
 * from the connection and does not reopen, so a branch that got the target
 * numbers wrong would lose a customer's entire history with nothing to retry.
 */
class CompleteEmbeddedSignup
{
    public function __construct(
        private readonly ConnectWhatsappAccount $connect,
        private readonly ClaimNumberForSeller $claim,
    ) {}

    /**
     * `$seller`, when given, is the person whose own handset this is, and the
     * line is claimed for them. Null from the session-backed endpoint, where
     * `auth()` answers for the connector and a renewed line keeps its owner.
     *
     * @return array{accounts: Collection<int, WhatsappAccount>, mixedPortfolios: bool}
     */
    public function handle(
        Organization $organization,
        string $code,
        bool $isCoexistence,
        ?string $phoneNumberId,
        ?User $seller = null,
    ): array {
        // The gate belongs to the server, not to the disabled button on screen.
        // With no decision on record there is no connecting — and Meta is never
        // even called, because the code is only exchanged after this line.
        abort_if(
            ! $organization->hasDecidedAboutHistoryImport(),
            422,
            'Antes de conectar, escolha se o histórico do celular deve ser importado.',
        );

        $accounts = $this->connect->handle($code, $seller, $phoneNumberId);

        // Before the import dispatch, and inside the same request: the claim is
        // two ordinary writes and the import is a 24h window opening. If the
        // order were reversed a slow claim would be eating that window.
        if ($seller) {
            $this->claim->handle($seller, $phoneNumberId);
        }

        if ($isCoexistence) {
            $this->importBusinessAppData(
                $accounts,
                $phoneNumberId,
                $organization->import_whatsapp_history,
            );
        }

        return [
            'accounts' => $accounts,
            // Meta lets whoever runs Embedded Signup pick a fresh personal
            // portfolio instead of the company's own — silently, with no error.
            // This is the only place that finds out, right after a new WABA is
            // recorded.
            'mixedPortfolios' => WhatsappAccount::hasMixedBusinessIds(),
        ];
    }

    /**
     * Meta's window is 24h from here, so the import goes to the queue
     * immediately.
     *
     * The number reported by the popup is what counts; failing that, all of the
     * WABA's. Importing from one number too many costs a refused call — failing
     * to import costs the customer's entire past, with no way back.
     *
     * With more than one WABA in the same pass, the announced number only counts
     * for the WABA that owns it: sending it to the others would be a refused call
     * and would leave their legitimate numbers unimported.
     *
     * `$importHistory` is the organization's LGPD decision, resolved by the
     * caller and carried by the job: see ImportWhatsAppBusinessAppData's
     * constructor.
     *
     * @param  Collection<int, WhatsappAccount>  $accounts
     */
    private function importBusinessAppData(
        Collection $accounts,
        ?string $phoneNumberId,
        bool $importHistory,
    ): void {
        // `/phone_numbers` may not list the freshly onboarded number yet, and
        // "no WABA recognizes it" is not the same as "it does not exist". There
        // the announced number still goes to all of them, as it did before there
        // was an owner.
        //
        // `filled`, not truthiness: the popup can send the field empty, and ""
        // has to count as not reported — dispatching it would be a job asking to
        // import no number at all.
        $hasOwner = filled($phoneNumberId) && $accounts->contains(
            fn (WhatsappAccount $account) => $this->numbersOf($account)->contains($phoneNumberId)
        );

        foreach ($accounts as $account) {
            $numbers = $this->numbersOf($account);

            $targets = match (true) {
                filled($phoneNumberId) && ! $hasOwner => [$phoneNumberId],
                $numbers->contains($phoneNumberId) => [$phoneNumberId],
                default => $numbers->all(),
            };

            foreach ($targets as $number) {
                ImportWhatsAppBusinessAppData::dispatch(
                    $account->organization_id,
                    $account->waba_id,
                    (string) $number,
                    $importHistory,
                );
            }
        }
    }

    /**
     * @return Collection<int, string>
     */
    private function numbersOf(WhatsappAccount $account): Collection
    {
        return $account->numbers->pluck('phone_number_id')->map(fn ($number) => (string) $number);
    }

    /**
     * How a connection is announced, shared so both entry points name the same
     * numbers the same way.
     *
     * @param  Collection<int, WhatsappAccount>  $accounts
     */
    public function describe(Collection $accounts): string
    {
        $numbers = $accounts->flatMap(fn ($account) => $account->numbers)->map->label();

        return $numbers->isNotEmpty()
            ? $numbers->join(', ')
            : $accounts->pluck('waba_id')->join(', ');
    }
}
