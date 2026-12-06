<?php

namespace App\Enums;

use App\Actions\FollowUp\RecordWait;
use Illuminate\Support\Carbon;

/**
 * One answer a salesperson can give to a question on the home.
 *
 * Every question offers three of these ({@see FollowUpSignal::choices()}), and
 * the value is what `follow_up_answers.action` stores — the raw fact of what
 * was pressed. Grouping them into "aceitou / adiou / dispensou" is
 * {@see outcome()}, derived on read, so a regrouping later restates nothing.
 *
 * Two families, and the split decides `quietUntil()`:
 *
 * - **Answers that change the record** — completing, rescheduling, closing a
 *   deal. The change itself removes the reason the question was asked, so
 *   there is nothing to keep quiet.
 * - **Answers that change nothing** — opening the conversation, "lembrar
 *   depois", "não faz sentido". The record still reads exactly as it did, so
 *   without a quiet period the same question would be back on the next load.
 */
enum FollowUpAction: string
{
    /** Opens the customer's chat in the seller's own WhatsApp, text prefilled. */
    case OpenWhatsapp = 'open_whatsapp';

    case RemindTomorrow = 'remind_tomorrow';

    case RemindInThreeDays = 'remind_3_days';

    case RemindInAWeek = 'remind_7_days';

    /** "Não faz sentido" — the question was wrong, which is worth counting. */
    case Dismiss = 'dismiss';

    /** The task was done, or the customer kept the promise. */
    case Complete = 'complete';

    case RescheduleToday = 'reschedule_today';

    case RescheduleTomorrow = 'reschedule_tomorrow';

    /** "Não fechou" — the deal moves to the organization's lost step. */
    case MarkLost = 'mark_lost';

    /**
     * Not a button: a reading somebody paid for said to wait, or that the move
     * is the customer's ({@see RecordWait}). Stored as
     * an answer so the queue keeps the customer quiet on its own clock — the
     * cached reading lasts half an hour — and so the report can count it,
     * apart from what people pressed.
     */
    case Wait = 'wait';

    /**
     * How long an answer about a customer keeps that customer off the queue.
     *
     * Opening the conversation buys three days: long enough for a reply, and a
     * reply (or the seller's own message) moves the record anyway. A dismissal
     * buys two weeks — "this was the wrong question" should not come back on
     * Monday. The reminders mean what they say, from the start of that day, so
     * "amanhã" is tomorrow morning and not tomorrow at this minute. A wait
     * takes its day from the reading when it named one; three days is the
     * fallback.
     */
    public function quietUntil(): Carbon
    {
        return match ($this) {
            self::OpenWhatsapp => now()->addDays(3),
            self::RemindTomorrow => now()->addDay()->startOfDay(),
            self::RemindInThreeDays => now()->addDays(3)->startOfDay(),
            self::RemindInAWeek => now()->addDays(7)->startOfDay(),
            self::Dismiss => now()->addDays(14),
            self::Wait => now()->addDays(3),
            self::Complete, self::RescheduleToday, self::RescheduleTomorrow, self::MarkLost => now(),
        };
    }

    /**
     * What the answer means, for whoever is measuring whether the questions
     * are any good: taken, put off, or turned down.
     */
    public function outcome(): string
    {
        return match ($this) {
            self::OpenWhatsapp, self::Complete, self::RescheduleToday, self::MarkLost => 'accepted',
            self::RemindTomorrow, self::RemindInThreeDays, self::RemindInAWeek, self::RescheduleTomorrow => 'snoozed',
            self::Dismiss => 'dismissed',
            self::Wait => 'waited',
        };
    }

    /**
     * The sentence the home says back, beside "Desfazer".
     */
    public function done(FollowUpSignal $signal): string
    {
        return match ($this) {
            self::OpenWhatsapp => 'Conversa aberta no seu WhatsApp',
            self::RemindTomorrow => 'Pergunto de novo amanhã',
            self::RemindInThreeDays => 'Pergunto de novo em 3 dias',
            self::RemindInAWeek => 'Pergunto de novo em 7 dias',
            self::Dismiss => 'Não pergunto mais por 14 dias',
            self::Complete => $signal === FollowUpSignal::OverduePromise
                ? 'Promessa marcada como cumprida'
                : 'Tarefa concluída',
            self::RescheduleToday => 'Tarefa remarcada para hoje',
            self::RescheduleTomorrow => 'Tarefa remarcada para amanhã',
            self::MarkLost => 'Negócio movido para não concretizado',
            self::Wait => 'Não é hora — pergunto depois',
        };
    }
}
