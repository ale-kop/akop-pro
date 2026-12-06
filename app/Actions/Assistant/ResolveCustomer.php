<?php

namespace App\Actions\Assistant;

use App\Models\Customer;
use App\Models\User;
use App\Support\Search\Unaccented;
use App\Support\WhatsApp\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns "o João" into a Customer row, or into a question.
 *
 * Harder than classifying the intent, and the reason is that people do not
 * speak in primary keys. They write a first name, a nickname, half a company,
 * a name with the accents left off because they are typing while walking, or —
 * when WhatsApp opened the record with no name to give it — the digits read
 * back off the screen. The ladder below goes from certain to merely likely and
 * stops at the first rung that finds anything, so an exact match is never
 * diluted by a fuzzy one.
 *
 * Accents are not part of any rung's question: every comparison here folds them
 * on both sides (`Unaccented`), so "Sonia" is "Sônia" at the *exact* rung
 * rather than hopefully at the similarity one.
 *
 * It only ever searches inside the current tenant — the caller has entered the
 * salesperson's organization, and both the global scope and RLS apply. The name
 * arriving from the classifier is treated as a search string and nothing more.
 */
class ResolveCustomer
{
    /**
     * More than this and a numbered list stops being a shortcut. Somebody
     * facing eight options is better served opening the app.
     */
    public const MAX_CANDIDATES = 5;

    /**
     * Below this many digits, what arrived is not a phone number. Eight is a
     * Brazilian subscriber number with no area code — already too little to
     * find anybody with, and the shortest thing still worth trying.
     *
     * It buys speed, not correctness: this rung runs first on *every*
     * resolution, "o João" included, and without the guard each of them pays
     * for a scan that folds `phone` row by row to match nothing. Correctness is
     * the ladder's, which falls through to the name rungs either way.
     */
    private const MIN_PHONE_DIGITS = 8;

    /**
     * @return Collection<int, Customer> empty (nobody), one (resolved), or several (ambiguous)
     */
    public function handle(User $seller, string $name): Collection
    {
        $name = $this->normalize($name);

        if (blank($name)) {
            return collect();
        }

        foreach ([
            fn () => $this->byPhone($name),
            fn () => $this->exact($name),
            fn () => $this->contains($name),
            fn () => $this->firstName($name),
            fn () => $this->similar($name),
        ] as $attempt) {
            $found = $attempt();

            if ($found->isNotEmpty()) {
                return $this->hydrate($this->prefer($seller, $found));
            }
        }

        return collect();
    }

    /**
     * What arrives is a search string, so it is folded like one.
     *
     * **Both doors into this class have to fold the same way, and only one of
     * them was.** `Shortcuts` squishes and trims punctuation before it calls;
     * the classifier passed the model's answer through `trim()` alone. So a
     * name that came back carrying the question mark it was asked with —
     * "Renato Barros?" — missed the `exact` rung, fell to `firstName`, and was
     * answered with a numbered list of every Renato. The salesperson had named
     * exactly one person and was asked which one they meant.
     *
     * It is silent in the worst way: the reply is a legitimate one, so nothing
     * anywhere reports a problem, and the only symptom is being asked a
     * question that was already answered. Same shape as the folding rules
     * `Unaccented` and `PhoneNumber` state — one side folded and not the other
     * — which is why the fix belongs here, at the single door, rather than in
     * whichever caller is found to be wrong next.
     *
     * Only the edges: an internal dot or comma belongs to the name ("Cia.
     * Brasil"), and the interior is never touched.
     */
    private function normalize(string $name): string
    {
        return Str::of($name)->squish()->trim(" \t\n\r\0\x0B?!.,;:")->value();
    }

    /**
     * Re-reads the survivors as whole models.
     *
     * The ladder above selects three columns, because `similar()` scores the
     * organization's entire customer list in PHP and hydrating all of it would
     * be wasteful. But a *result* is handed to a policy and to commands that
     * read contacts, summaries and `organization_id` — and a model missing a
     * column does not return null for it, it throws `MissingAttributeException`
     * from inside the policy. One extra query on at most five ids is the cost
     * of that not happening on a queue worker.
     *
     * @param  Collection<int, Customer>  $found
     * @return Collection<int, Customer>
     */
    private function hydrate(Collection $found): Collection
    {
        return Customer::with('company:id,name')
            ->whereIn('id', $found->pluck('id'))
            ->orderBy('name')
            ->get();
    }

    /**
     * The first rung, because a number is an identifier and the four below are
     * degrees of resemblance — reaching the right record by phone and then
     * having it diluted by somebody with a similar name would be backwards.
     *
     * Salespeople do reach for a number: a customer WhatsApp opened with no
     * name in the address book is filed as "+5520981234567", and reading the
     * digits back off the screen is the only handle there is on that record.
     *
     * Both columns answer here, and they are stored on purpose in two different
     * shapes. `whatsapp_number` is normalized — it is the key the webhook
     * resolves against — so it is compared as it sits. `phone` is deliberately
     * free text (`UpdateCustomerRequest` validates it as a string and leaves it
     * alone), holding "(20) 98123-4567" exactly as somebody typed it, so the
     * column is folded to digits before the comparison. Folding one side and
     * not the other is the failure `Unaccented` and `PhoneNumber` both exist to
     * prevent, and it is silent: the query runs and matches nothing.
     */
    private function byPhone(string $name): Collection
    {
        // "Loja 2 Irmãos" is a name, and asking the database whether it is a
        // phone number costs a scan to be told no.
        if (strlen(PhoneNumber::normalize($name)) < self::MIN_PHONE_DIGITS) {
            return collect();
        }

        $variants = PhoneNumber::searchVariants($name);

        return $this->query()
            ->where(function (Builder $query) use ($variants) {
                $query
                    ->whereIn('whatsapp_number', $variants)
                    ->orWhereIn(DB::raw("regexp_replace(phone, '\\D', '', 'g')"), $variants);
            })
            ->limit(self::MAX_CANDIDATES + 1)
            ->get();
    }

    private function exact(string $name): Collection
    {
        return Unaccented::equals($this->query(), 'name', $name)->get();
    }

    private function contains(string $name): Collection
    {
        return Unaccented::contains($this->query(), 'name', $name)
            ->limit(self::MAX_CANDIDATES + 1)
            ->get();
    }

    /**
     * "João" against "João Silva" — the common case, since almost nobody types
     * a customer's surname into a chat.
     */
    private function firstName(string $name): Collection
    {
        return Unaccented::equals($this->query(), "split_part(name, ' ', 1)", Str::before($name, ' '))
            ->limit(self::MAX_CANDIDATES + 1)
            ->get();
    }

    /**
     * Last resort, for letters transposed and syllables missing.
     *
     * It used to carry the accents too, and badly: byte similarity scores
     * "Joao" against "João" at 66% and "Sonia" against "Sônia Souza" at 47%,
     * both below the threshold. Accents are folded on every rung now, so what
     * reaches here is genuinely a typo — and both sides arrive folded, so a
     * tilde no longer spends part of the score.
     *
     * Ranked in PHP rather than in SQL: `similarity()` needs pg_trgm, and a
     * customer list is small enough per organization that the difference is not
     * measurable. `similar_text` on a few hundred rows costs less than the AI
     * call that produced the name in the first place.
     */
    private function similar(string $name): Collection
    {
        $target = Unaccented::text($name);

        return $this->query()
            ->get()
            ->map(function (Customer $customer) use ($target) {
                similar_text($target, Unaccented::text($customer->name), $percent);

                return [$customer, $percent];
            })
            // Below this it is guessing, and confidently showing the wrong
            // customer's briefing is worse than admitting we did not find them.
            ->filter(fn (array $scored) => $scored[1] >= 72)
            ->sortByDesc(fn (array $scored) => $scored[1])
            ->take(self::MAX_CANDIDATES)
            ->map(fn (array $scored) => $scored[0])
            ->values();
    }

    /**
     * When several match, the ones this salesperson actually works come first —
     * and if only one of them is theirs, the ambiguity was never real.
     *
     * A colleague's customer is still reachable (the org shares its records,
     * the same as every screen in the app), just never the answer chosen for
     * somebody who has their own customer by that name.
     */
    private function prefer(User $seller, Collection $found): Collection
    {
        $own = $found->where('assigned_to', $seller->id);

        return ($own->count() === 1 ? $own : $found)
            ->take(self::MAX_CANDIDATES)
            ->values();
    }

    private function query()
    {
        return Customer::query()->select(['id', 'name', 'assigned_to'])->orderBy('name');
    }
}
