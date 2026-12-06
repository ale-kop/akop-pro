<?php

namespace App\Enums;

/**
 * What kind of thing stood out in a conversation.
 *
 * **A closed list, and the model only chooses from it.** Free labels would
 * drift — "Risco", "Cuidado" and "Alerta" for one thing — and then the colour
 * would stop meaning anything and the labels could not be counted. The value is
 * what the model answers (English, like every other closed vocabulary handed to
 * a model here); `label()` is what a salesperson reads.
 */
enum HighlightKind: string
{
    /** Pushback the customer voiced: price, a competitor, a doubt, a complaint. */
    case Objection = 'objection';

    /** Who approves, signs or weighs in on the decision. */
    case DecisionMaker = 'decision_maker';

    /** A concrete sign of moving forward: asked for the contract, budget approved. */
    case BuyingSignal = 'buying_signal';

    /** A constraint in time the customer named: "preciso receber até o dia 20". */
    case Timing = 'timing';

    /**
     * **Retired, with {@see Constraint}, on 2026-11-07**: an audit of the 40 on
     * record found 4 right (docs-and-specs/customer-ficha.md). The scan no
     * longer asks for either and refuses both; the cases stay because rows
     * refused with "Não é isso" before then still carry them.
     *
     * What the customer wants, in their own words — a buying criterion:
     * "preciso que não pare a operação". A standing fact about the customer,
     * not about this week of the negotiation.
     */
    case Want = 'want';

    /**
     * A standing limit the customer works under: an authority ceiling ("eu
     * aprovo sozinho até 50 mil") or a policy ("a gente só troca de fornecedor
     * em janeiro"). Who signs is "Decisão"; a date for this negotiation is
     * "Prazo".
     */
    case Constraint = 'constraint';

    public function label(): string
    {
        return match ($this) {
            self::Objection => 'Atenção',
            self::DecisionMaker => 'Decisão',
            self::BuyingSignal => 'A favor',
            self::Timing => 'Prazo',
            self::Want => 'O que quer',
            self::Constraint => 'Alçada / restrição',
        };
    }

    /**
     * The label's colour. Written out whole, so Tailwind can see every class.
     * The `-ink` tones because the label is small text, not an icon.
     */
    public function labelClasses(): string
    {
        return match ($this) {
            self::Objection, self::Timing, self::Constraint => 'text-hot-ink',
            self::DecisionMaker, self::Want => 'text-accent-ink',
            self::BuyingSignal => 'text-good-ink',
        };
    }

    /**
     * How long after it was said a highlight is still worth putting in front
     * of somebody. Null means "until something replaces it": who signs does not
     * change because a fortnight passed.
     *
     * A "Prazo" with a date is current until that date, and only falls back on
     * this when the phrase named no day ("o quanto antes").
     */
    public function freshForDays(): ?int
    {
        return match ($this) {
            self::Objection, self::BuyingSignal, self::Timing => 14,
            self::DecisionMaker, self::Want, self::Constraint => null,
        };
    }

    /**
     * A fact about who the customer is rather than a moment of a negotiation —
     * the two kinds of docs-and-specs/customer-ficha.md, step C.
     *
     * Retired (see {@see Want}): the scan refuses them, and the prompts and the
     * home leave out any row that predates that.
     */
    public function isStandingFact(): bool
    {
        return in_array($this, [self::Want, self::Constraint], true);
    }

    /**
     * @return array<int, string> the values of the kinds {@see isStandingFact()} holds for
     */
    public static function standingFacts(): array
    {
        return array_values(array_map(
            fn (self $kind) => $kind->value,
            array_filter(self::cases(), fn (self $kind) => $kind->isStandingFact()),
        ));
    }

    /**
     * Whose words may be quoted for it.
     *
     * Always the customer's, and for "Decisão" and "Alçada / restrição"
     * also the salesperson's own note of a call ("o diretor que assina é o
     * Rogério") — the owner's decision of 2026-11-05, extended to the limit a
     * customer states on a call. "O que quer" is the customer's words only.
     * Never the salesperson's WhatsApp message: what they wrote to the
     * customer is not evidence of where the customer stands.
     *
     * @return array<int, string> the scan's own labels: "cliente", "registro"
     */
    public function quotableFrom(): array
    {
        return match ($this) {
            self::DecisionMaker, self::Constraint => ['cliente', 'registro'],
            default => ['cliente'],
        };
    }
}
