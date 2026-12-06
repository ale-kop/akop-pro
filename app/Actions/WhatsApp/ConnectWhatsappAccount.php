<?php

namespace App\Actions\WhatsApp;

use App\Exceptions\WhatsAppApiException;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use App\Support\WhatsApp\PhoneNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Completes Meta's Embedded Signup.
 *
 * Receives the `code` the popup returns through the `FB.login` callback. Here it
 * becomes the customer's system token, we find out which WABAs they authorized,
 * we subscribe the webhooks and persist the link — each WABA in
 * `whatsapp_accounts` and **all** of its numbers in `whatsapp_numbers`, one per
 * salesperson.
 *
 * A customer can authorize more than one portfolio in the same pass: every WABA
 * from granular_scopes is connected, not just the first. Connecting one and
 * ignoring the rest would leave the customer with half their conversations
 * entering the system with no signal that anything was missing.
 */
class ConnectWhatsappAccount
{
    /**
     * `$connectedBy` is whoever the line is checked against — their login
     * handset is the only line this may connect or renew. Defaults to the
     * signed-in user.
     *
     * `$phoneNumberId` is the number Meta's popup reported it onboarded, when
     * it reported one. See `guardTheLineIsTheLoginHandset()`.
     *
     * @return Collection<int, WhatsappAccount>
     */
    public function handle(string $code, ?User $connectedBy = null, ?string $phoneNumberId = null): Collection
    {
        $connectedBy ??= auth()->user();

        // Before Meta is called at all: with no login handset there is nothing
        // the line could be checked against. The screens do not offer the
        // button in this state; this is for a request that skipped them.
        if (! $connectedBy?->hasVerifiedWhatsapp()) {
            throw new WhatsAppApiException(
                'Antes de conectar, cadastre e confirme o seu telefone na Visão geral do AKOP Pro. '
                .'A linha conectada tem que ser esse mesmo número. Se o número já ficou conectado na Meta, '
                .'desconecte pelo app WhatsApp Business, em Configurações → Conta → Business Platform → Desconectar.',
                status: 422,
            );
        }

        $token = $this->exchangeCode($code);
        $tokenData = $this->debugToken($token);
        $expiresAt = $this->tokenExpiresAt($tokenData);

        // Everything that talks to Meta happens before the transaction: an HTTP
        // call with the lock open holds the row for the duration of the network.
        $connections = collect($this->resolveWabaIds($tokenData))
            ->map(function (string $wabaId) use ($token) {
                $this->guardAgainstAnotherOrganization($wabaId);

                $phones = $this->phoneNumbers($wabaId, $token);

                $this->guardAgainstNumbersOfAnotherOrganization($phones);

                return [
                    'waba_id' => $wabaId,
                    'business_id' => $this->businessId($wabaId, $token),
                    'phones' => $phones,
                ];
            });

        // Between the reads and the writes, where a refusal keeps nothing: no
        // token stored, no number recorded, no webhook subscribed — and, since
        // the history import is dispatched only after this returns, no import
        // spending the 24-hour window on a line that was never going to be ours.
        $this->guardTheLineIsTheLoginHandset($connections, $connectedBy, $phoneNumberId, $token);
        $this->guardOnlyRenewals($connections, $connectedBy);

        // Only after all of them pass: subscribing one WABA and aborting on the
        // next would leave webhooks arriving for an account never recorded.
        $connections->each(fn (array $connection) => $this->subscribeApp($connection['waba_id'], $token));

        try {
            $accounts = DB::transaction(fn () => $connections->map(function (array $connection) use ($token, $expiresAt, $connectedBy) {
                $account = WhatsappAccount::updateOrCreate(
                    ['waba_id' => $connection['waba_id']],
                    [
                        'user_id' => $connectedBy?->getKey(),
                        'business_id' => $connection['business_id'],
                        'access_token' => $token,
                        'token_expires_at' => $expiresAt,
                        'subscribed_at' => now(),
                    ],
                );

                $this->syncNumbers($account, $connection['phones']);

                return $account;
            }));
        } catch (UniqueConstraintViolationException) {
            // Two simultaneous connections of the same WABA (or the same
            // number): the check above passed for both, and the global unique
            // decided.
            throw $this->alreadyConnected();
        }

        return $accounts->each->load('numbers');
    }

    /**
     * Writes one record per WABA number.
     *
     * A line without an owner gets the member whose login handset it is, and
     * nobody when there is none — **never the person connecting**. A WABA can
     * carry other people's numbers, and `guardTheLineIsTheLoginHandset()` only
     * proves one of them is the connector's; stamping all of them with the
     * connector would hand them every message on lines they do not hold
     * (`Interaction::textVisibleTo()`). A line nobody holds yet is claimed the
     * moment its holder pairs the handset (`PairSellerNumber::bind()`).
     *
     * A line that already has an owner keeps it: reconnecting renews a token,
     * not who holds which phone. Numbers that disappeared from the WABA are not
     * deleted — Meta's response is paginated, and deleting by absence would risk
     * destroying the link to the salesperson because of an incomplete page.
     *
     * @param  array<int, array<string, mixed>>  $phones
     */
    private function syncNumbers(WhatsappAccount $account, array $phones): void
    {
        foreach ($phones as $phone) {
            if (blank($phone['id'] ?? null)) {
                continue;
            }

            $number = WhatsappNumber::firstOrNew(['phone_number_id' => $phone['id']]);

            $number->fill([
                'whatsapp_account_id' => $account->id,
                'display_phone_number' => $phone['display_phone_number'] ?? null,
                'verified_name' => $phone['verified_name'] ?? null,
            ]);

            $number->user_id ??= $number->handsetHolder()?->getKey();

            $number->save();
        }
    }

    /**
     * `waba_id` is unique across the whole database, but the `updateOrCreate`
     * below only sees the current organization — without this check, connecting a
     * WABA that already belongs to another organization would surface as a raw
     * unique-violation error on screen.
     */
    private function guardAgainstAnotherOrganization(string $wabaId): void
    {
        $owner = WhatsappAccount::organizationIdForWaba($wabaId);

        if ($owner && $owner !== Tenancy::current()?->id) {
            throw $this->alreadyConnected();
        }
    }

    /**
     * A number can be migrated from one business to another at Meta, so it does
     * not always arrive together with the WABA we already know. If any of the
     * WABA's numbers already belongs to another organization, the whole
     * connection stops here — accepting only the rest would leave webhook routing
     * ambiguous.
     *
     * @param  array<int, array<string, mixed>>  $phones
     */
    private function guardAgainstNumbersOfAnotherOrganization(array $phones): void
    {
        $current = Tenancy::current()?->id;

        foreach ($phones as $phone) {
            if (blank($phone['id'] ?? null)) {
                continue;
            }

            $owner = WhatsappNumber::organizationIdForPhoneNumber($phone['id']);

            if ($owner && $owner !== $current) {
                throw new WhatsAppApiException(
                    'O número '.($phone['display_phone_number'] ?? $phone['id'])
                    .' já está conectado em outra conta do AKOP Pro. '
                    .'Desconecte-o lá antes de conectar aqui.',
                    status: 409,
                );
            }
        }
    }

    /**
     * The line connected is the connecting person's login handset, and nothing
     * else — one person, one number, one line.
     *
     * Nobody types a number into AKOP Pro for this, and Meta's popup offers no
     * way to pre-fill or restrict the line, so a different number cannot be
     * prevented — only refused, here, after the popup and before anything is
     * kept:
     *
     * - with a number reported by the popup, that number must be the handset
     *   (`PhoneNumber::matches()`, so both Brazilian spellings pass);
     * - with none reported, a WABA must hold a number that is — unless every
     *   WABA authorized is one this organization already has, which is a token
     *   being renewed rather than a line being connected.
     *
     * A refused line stays connected *at Meta* — a number on both the Cloud API
     * and the WhatsApp Business app cannot be deregistered through the API — so
     * the refusal names both numbers and where the person undoes it.
     *
     * @param  Collection<int, array{waba_id: string, phones: array<int, array<string, mixed>>}>  $connections
     */
    private function guardTheLineIsTheLoginHandset(Collection $connections, User $connectedBy, ?string $phoneNumberId, string $token): void
    {
        $handset = $connectedBy->whatsapp_number;

        $phones = $connections->flatMap(fn (array $connection) => $connection['phones']);

        if (filled($phoneNumberId)) {
            // Meta's list can lag behind a number onboarded seconds ago; asking
            // for the number itself is what says which line it was.
            $reported = $phones->firstWhere('id', $phoneNumberId)['display_phone_number']
                ?? $this->displayPhoneNumber($phoneNumberId, $token);

            if (PhoneNumber::matches($reported, $handset)) {
                return;
            }

            throw $this->notTheLoginHandset($reported, $handset);
        }

        $renewing = $connections->every(
            fn (array $connection) => WhatsappAccount::where('waba_id', $connection['waba_id'])->exists()
        );

        if ($renewing || $phones->contains(fn (array $phone) => PhoneNumber::matches($phone['display_phone_number'] ?? null, $handset))) {
            return;
        }

        throw $this->notTheLoginHandset(null, $handset);
    }

    /**
     * Embedded Signup renews what it connected before, and connects nothing
     * new: a new number connects through the direct connection (owner, 2026-11-28). Hiding
     * the button is not removing the door — both `finish` endpoints reach here
     * — so the rule lives where the handset rule does, before anything is
     * kept.
     *
     * A renewal is a WABA this organization already has, or the handset being
     * a line it already reads. The superadmin is the exception, and only for
     * the App Review evidence screen (`/whatsapp`, `x-whatsapp.connect-card`),
     * where AKOP Pro demonstrates Embedded Signup on its own organization —
     * `EnsureSuperadmin` keeps everybody else from that card.
     *
     * @param  Collection<int, array{waba_id: string, phones: array<int, array<string, mixed>>}>  $connections
     */
    private function guardOnlyRenewals(Collection $connections, User $connectedBy): void
    {
        if ($connectedBy->isSuperadmin()) {
            return;
        }

        $knownAccounts = $connections->every(
            fn (array $connection) => WhatsappAccount::where('waba_id', $connection['waba_id'])->exists()
        );

        $knownLine = WhatsappNumber::query()
            ->get(['display_phone_number'])
            ->contains(fn (WhatsappNumber $number) => PhoneNumber::matches($number->display_phone_number, $connectedBy->whatsapp_number));

        if ($knownAccounts || $knownLine) {
            return;
        }

        throw new WhatsAppApiException(
            'A conexão pela Meta agora serve só para reconectar um número que já estava conectado. '
            .'Conecte o seu WhatsApp pelo AKOP Pro, na Visão geral. Nada foi guardado aqui, mas na Meta '
            .'o número ficou conectado: para desfazer, abra o app WhatsApp Business nesse celular e vá em '
            .'Configurações → Conta → Business Platform → Desconectar.',
            status: 422,
        );
    }

    private function notTheLoginHandset(?string $connected, string $handset): WhatsAppApiException
    {
        $expected = PhoneNumber::display($handset);

        $what = $connected
            ? 'O número conectado ('.PhoneNumber::display($connected).') não é o celular da sua conta ('.$expected.').'
            : 'Nenhum número desta conexão é o celular da sua conta ('.$expected.').';

        return new WhatsAppApiException(
            $what.' Conecte o mesmo número com que você entra no AKOP Pro. Nada foi guardado aqui, mas na Meta '
            .'o número ficou conectado: para desfazer, abra o app WhatsApp Business nesse celular e vá em '
            .'Configurações → Conta → Business Platform → Desconectar.',
            status: 422,
        );
    }

    private function displayPhoneNumber(string $phoneNumberId, string $token): ?string
    {
        $response = Http::whatsapp($token)->get("/{$phoneNumberId}", [
            'fields' => 'display_phone_number',
        ]);

        if ($response->failed()) {
            throw WhatsAppApiException::fromResponse($response);
        }

        return $response->json('display_phone_number');
    }

    private function alreadyConnected(): WhatsAppApiException
    {
        return new WhatsAppApiException(
            'Este WhatsApp Business já está conectado em outra conta do AKOP Pro. '
            .'Desconecte-o lá antes de conectar aqui.',
            status: 409,
        );
    }

    /**
     * Without `redirect_uri`: it belongs to the redirect-hosted flow, which the
     * product does not offer, and sending it would make Meta refuse the exchange
     * of the popup's code.
     */
    private function exchangeCode(string $code): string
    {
        $response = Http::whatsapp('')->get('/oauth/access_token', [
            'client_id' => config('services.whatsapp.app_id'),
            'client_secret' => config('services.whatsapp.app_secret'),
            'code' => $code,
        ]);

        if ($response->failed() || blank($response->json('access_token'))) {
            throw WhatsAppApiException::fromResponse($response);
        }

        return $response->json('access_token');
    }

    /**
     * What Meta knows about the freshly exchanged token: granted scopes and
     * expiry.
     *
     * @return array<string, mixed>
     */
    private function debugToken(string $token): array
    {
        $appToken = config('services.whatsapp.app_id').'|'.config('services.whatsapp.app_secret');

        $response = Http::whatsapp('')->get('/debug_token', [
            'input_token' => $token,
            'access_token' => $appToken,
        ]);

        if ($response->failed()) {
            throw WhatsAppApiException::fromResponse($response);
        }

        return $response->json('data', []);
    }

    /**
     * The customer's token does not directly say which WABA it is. debug_token
     * returns granular_scopes, and the target_ids of
     * whatsapp_business_management are exactly the authorized WABAs — all of
     * them.
     *
     * @param  array<string, mixed>  $tokenData
     * @return array<int, string>
     */
    private function resolveWabaIds(array $tokenData): array
    {
        $wabaIds = collect($tokenData['granular_scopes'] ?? [])
            ->where('scope', 'whatsapp_business_management')
            ->flatMap(fn (array $scope) => $scope['target_ids'] ?? [])
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($wabaIds)) {
            throw new WhatsAppApiException(
                'O cliente concluiu o cadastro sem autorizar nenhuma conta do WhatsApp Business.',
            );
        }

        return $wabaIds;
    }

    /**
     * When the token expires.
     *
     * Embedded Signup usually returns a system token with no expiry —
     * `expires_at: 0`, which becomes null here. But when Meta returns the
     * temporary 24h one, recording the date is what makes an early warning
     * possible: without it, the symptom is sending starting to fail silently
     * while the webhook keeps arriving normally (see whatsapp:check-tokens).
     *
     * @param  array<string, mixed>  $tokenData
     */
    private function tokenExpiresAt(array $tokenData): ?Carbon
    {
        $expiresAt = (int) ($tokenData['expires_at'] ?? 0);

        if ($expiresAt <= 0) {
            return null;
        }

        // `token_expires_at` is a naive `timestamp without time zone` column:
        // whatever clock value is written is exactly what comes back on read,
        // reinterpreted in `config('app.timezone')`. `createFromTimestamp()`
        // defaults to UTC regardless of that config, so without pinning it
        // explicitly here, the write (UTC clock value) and the read (same
        // string, reinterpreted in the app's timezone) would silently
        // disagree by the app/UTC offset.
        return Carbon::createFromTimestamp($expiresAt, config('app.timezone'));
    }

    /**
     * All of the WABA's numbers — in Coexistence, one per salesperson. The Graph
     * API's default limit is 25; Meta does not allow more than that in a WABA
     * today, and the explicit ceiling avoids depending on the default.
     *
     * @return array<int, array<string, mixed>>
     */
    private function phoneNumbers(string $wabaId, string $token): array
    {
        $response = Http::whatsapp($token)->get("/{$wabaId}/phone_numbers", [
            'fields' => 'id,display_phone_number,verified_name',
            'limit' => 100,
        ]);

        if ($response->failed()) {
            throw WhatsAppApiException::fromResponse($response);
        }

        return $response->json('data', []);
    }

    private function businessId(string $wabaId, string $token): ?string
    {
        $response = Http::whatsapp($token)->get("/{$wabaId}", [
            'fields' => 'id,name,owner_business_info',
        ]);

        return $response->json('owner_business_info.id');
    }

    /**
     * Without this the app receives none of the customer's WABA webhooks —
     * including the Coexistence fields (smb_message_echoes, smb_app_state_sync).
     */
    private function subscribeApp(string $wabaId, string $token): void
    {
        $response = Http::whatsapp($token)->post("/{$wabaId}/subscribed_apps");

        if ($response->failed()) {
            throw WhatsAppApiException::fromResponse($response);
        }
    }
}
