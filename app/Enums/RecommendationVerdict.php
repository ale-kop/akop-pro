<?php

namespace App\Enums;

/**
 * What AKOP Pro thinks should happen with one customer right now.
 *
 * **Two of the four exist so that "do nothing" is an available answer**, and
 * that is the whole reason this is a closed vocabulary rather than a sentence.
 * A model asked what the next step is always produces one — it is what the
 * briefing's `next_action` does today, which is how a thread that died in March
 * still reads as momentum. Given four verdicts and told which ones mean silence,
 * it can decline; given a blank line, it cannot.
 *
 * `Wait` and `NotEnough` are not the same answer and must never be collapsed.
 * *Esperar* is a decision with a reason behind it — the ball is in play and
 * moving now is the wrong move. *Sem base* is the absence of one, and saying so
 * out loud is what stops advice from being invented to fill the panel. A
 * salesperson who cannot tell the two apart learns to distrust both.
 *
 * Unlike {@see AssistantIntent}, the value here *is* what the model answers:
 * that prompt reads a salesperson's raw Portuguese and this one reads a dossier
 * under English instructions, like every other analysis in the app. `tryFrom()`
 * degrades an invented verdict to nothing, which the service reads as
 * `NotEnough` — the safe direction, and the only direction that does not put
 * words in a seller's mouth.
 */
enum RecommendationVerdict: string
{
    /** Reach out now. Carries a channel and an opening line, or it is demoted. */
    case Act = 'act';

    /** Deliberately do nothing yet — the reason and, when there is one, until when. */
    case Wait = 'wait';

    /** The customer owes the next move, and a date on record says when. */
    case TheirMove = 'their_move';

    /** The record does not support advice. Not a failure — an honest answer. */
    case NotEnough = 'not_enough';

    public function label(): string
    {
        return match ($this) {
            self::Act => 'Agir agora',
            self::Wait => 'Esperar',
            self::TheirMove => 'Com o cliente',
            self::NotEnough => 'Sem base',
        };
    }

    /**
     * Whether this verdict asks the salesperson to do something today.
     *
     * Read by the reply and the panel to decide whether an opening line is
     * shown at all — and, later, by anything that wants to count how much of a
     * morning is actually actionable.
     */
    public function actionable(): bool
    {
        return $this === self::Act;
    }

    /**
     * The marker that opens the line on WhatsApp, where there is no chip.
     *
     * Deliberately not a traffic light: `wait` is a correct answer, not a
     * warning, and colouring it amber teaches people to read silence as a
     * problem to fix.
     */
    public function marker(): string
    {
        return match ($this) {
            self::Act => '🎯',
            self::Wait => '⏳',
            self::TheirMove => '📩',
            self::NotEnough => '🤷',
        };
    }

    /**
     * The same marker for the screen, as a Heroicon name — the panel draws
     * icons, not emoji, which render differently on every system.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Act => 'bolt',
            self::Wait => 'clock',
            self::TheirMove => 'envelope',
            self::NotEnough => 'question-mark-circle',
        };
    }
}
