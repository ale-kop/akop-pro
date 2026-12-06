<?php

namespace App\Services\Customers;

use App\Enums\InteractionType;
use App\Models\ConversationShare;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\User;
use App\Support\Customers\SharedConversation;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The one exception to "only the line's owner reads a message's words": a link
 * the owner issues, for a selection they previewed (README, "A message's
 * words are its line owner's").
 *
 * Three things hold it, and each is somewhere a well-meaning change would
 * loosen it:
 *
 * - **The selection is the owner's own WhatsApp rows with this customer**, the
 *   same constraint `Interaction::textVisibleTo()` applies one row at a time:
 *   `type = whatsapp AND user_id = owner`. Never another owner's line, never a
 *   file.
 * - **What is shared is what the owner saw.** The preview carries each row's
 *   hash; issuing keeps only the rows whose words still hash the same, and
 *   opening re-reads the rows and keeps only those that still do. A transcript
 *   that arrived after the preview, an edit, an "apagar para todos" — each
 *   drops its row rather than slipping new or withdrawn words into a link.
 * - **Opening writes nothing.** The visitor's session, tenant and support
 *   visit are untouched, which is what makes two links in two tabs independent
 *   with no mechanism for it.
 */
class ConversationSharing
{
    /** Never silently cut: a longer period is refused and asked to be shorter. */
    public const MAX_MESSAGES = 500;

    /**
     * The owner's messages with this customer in a period, oldest first —
     * exactly the rows a link from this period may hold.
     *
     * Left out: rows deleted for everyone (their words are already gone) and
     * voice notes still waiting for their transcript (their words are not
     * final yet, and the hash would drop them the moment they were).
     *
     * @return Collection<int, Interaction>
     */
    public function shareable(User $owner, Customer $customer, Carbon $from, Carbon $until): Collection
    {
        $rows = $this->ownedBy($owner, $customer)
            ->whereBetween('occurred_at', [$from->copy()->startOfDay(), $until->copy()->endOfDay()])
            ->whereNull('metadata->revoked_at')
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->limit(self::MAX_MESSAGES + 1)
            ->get()
            ->reject(fn (Interaction $interaction) => $interaction->awaitingTranscription())
            ->values();

        if ($rows->count() > self::MAX_MESSAGES) {
            throw ValidationException::withMessages([
                'from' => 'São mais de '.self::MAX_MESSAGES.' mensagens nesse período. Escolha um período menor.',
            ]);
        }

        return $rows;
    }

    /**
     * What a row's words looked like when the owner saw them. Only the words:
     * a receipt moving from "entregue" to "lida" must not change it.
     */
    public static function fingerprint(Interaction $interaction): string
    {
        return hash('sha256', (string) $interaction->content);
    }

    /**
     * Issues a link for the rows the owner previewed, returning its URL — the
     * only time the token exists outside the request.
     *
     * @param  array<int, array{id: int|string, hash: string}>  $items  what the preview carried
     */
    public function issue(User $owner, Customer $customer, array $items): string
    {
        $seen = collect($items)->mapWithKeys(fn (array $item) => [(int) $item['id'] => (string) $item['hash']]);

        $kept = $this->ownedBy($owner, $customer)
            ->whereKey($seen->keys()->all())
            ->whereNull('metadata->revoked_at')
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get()
            ->reject(fn (Interaction $interaction) => $interaction->awaitingTranscription())
            ->filter(fn (Interaction $interaction) => hash_equals($seen[$interaction->id], self::fingerprint($interaction)));

        if ($kept->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => 'As mensagens da prévia mudaram desde que ela foi aberta. Veja a prévia de novo.',
            ]);
        }

        $token = Str::random(48);

        ConversationShare::create([
            'customer_id' => $customer->id,
            'user_id' => $owner->id,
            'token_hash' => self::hashToken($token),
            'items' => $kept->map(fn (Interaction $interaction) => [
                'id' => $interaction->id,
                'hash' => self::fingerprint($interaction),
            ])->values()->all(),
            'expires_at' => now()->addHours(ConversationShare::TTL_HOURS),
        ]);

        return route('shared-conversation.show', ['token' => $token]);
    }

    /**
     * What a token opens, or null when it opens nothing — unknown, expired,
     * revoked, or its owner no longer a member.
     *
     * Read inside the link's organization (`Tenancy::runFor()` nests inside
     * whatever tenant the visitor stands in and restores it), and only after
     * the one door past the policy has named that organization.
     *
     * `$messages` false is the GET: who shared and until when, with no words,
     * so a link preview or a scanner reads nothing.
     */
    public function open(string $token, bool $messages = true): ?SharedConversation
    {
        $hash = self::hashToken($token);
        $organizationId = ConversationShare::organizationIdFor($hash);

        if ($organizationId === null) {
            return null;
        }

        return Tenancy::runFor($organizationId, function () use ($hash, $messages) {
            $share = ConversationShare::firstWhere('token_hash', $hash);

            if (! $share?->isLive()) {
                return null;
            }

            // A removed or moved owner is soft-deleted, and `find()` does not
            // see them: the link ends with their membership, with no hook in
            // `RemoveMember` or `MoveToOrganization`. `users` is outside RLS,
            // so the organization scope is dropped by name and the
            // organization compared by hand.
            $owner = User::withoutGlobalScope('organization')->find($share->user_id);
            $customer = Customer::find($share->customer_id);

            if (! $owner || $owner->organization_id !== $share->organization_id || ! $customer) {
                return null;
            }

            if (! $messages) {
                return new SharedConversation($owner->name, $customer->name, $share->expires_at, new Collection);
            }

            $seen = collect($share->items)->mapWithKeys(fn (array $item) => [(int) $item['id'] => (string) $item['hash']]);

            $kept = $this->ownedBy($owner, $customer)
                ->whereKey($seen->keys()->all())
                ->orderBy('occurred_at')
                ->orderBy('id')
                ->get()
                ->filter(fn (Interaction $interaction) => hash_equals($seen[$interaction->id], self::fingerprint($interaction)))
                ->values();

            return new SharedConversation(
                $owner->name,
                $customer->name,
                $share->expires_at,
                $kept,
                withdrawn: $seen->count() - $kept->count(),
            );
        });
    }

    /**
     * The owner's live links for this customer, newest first — the list they
     * revoke from.
     *
     * @return Collection<int, ConversationShare>
     */
    public function liveLinks(User $owner, Customer $customer): Collection
    {
        return ConversationShare::live()
            ->where('customer_id', $customer->id)
            ->where('user_id', $owner->id)
            ->latest('id')
            ->get();
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The one constraint every read here starts from: this owner's WhatsApp
     * rows with this customer.
     */
    private function ownedBy(User $owner, Customer $customer): Builder
    {
        return Interaction::query()
            ->where('customer_id', $customer->id)
            ->where('user_id', $owner->id)
            ->where('type', InteractionType::WhatsApp);
    }
}
