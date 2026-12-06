<?php

namespace App\Enums;

/**
 * Why the home is asking about a customer: something on record went cold.
 *
 * Every case is read live from the database — a date passed, a stage outstayed,
 * a conversation gone quiet. None is generated and none is stored, which is the
 * "Live" clock (AGENTS.md, "Three clocks"): the question is true exactly as
 * long as the row it was read from says so, and disappears the moment the row
 * changes.
 *
 * The order of the cases is the priority when one customer has several: what
 * the seller owes comes before what the customer owes, and both come before a
 * deal that is merely slow, because a date somebody named is a sharper fact
 * than an average.
 */
enum FollowUpSignal: string
{
    /** A task of the seller's whose day has passed. */
    case OverdueTask = 'overdue_task';

    /** Something the customer said they would do, by a day that has passed. */
    case OverduePromise = 'overdue_promise';

    /** An open deal that has outstayed its stage's `stale_after_days`. */
    case StaleDeal = 'stale_deal';

    /** An open deal whose customer nobody has spoken to in a week. */
    case SilentDeal = 'silent_deal';

    public function priority(): int
    {
        return array_search($this, self::cases(), true);
    }

    /**
     * Whether `subject_id` is a deal; otherwise it is an agenda entry.
     */
    public function aboutADeal(): bool
    {
        return in_array($this, [self::StaleDeal, self::SilentDeal], true);
    }

    /**
     * The three answers offered, in the order the buttons are drawn: the one
     * that does the thing, the one that puts it off, the one that says the
     * question no longer applies.
     *
     * @return array<int, array{action: FollowUpAction, label: string}>
     */
    public function choices(): array
    {
        return match ($this) {
            self::OverdueTask => [
                ['action' => FollowUpAction::RescheduleToday, 'label' => 'Sim, remarcar para hoje'],
                ['action' => FollowUpAction::RescheduleTomorrow, 'label' => 'Remarcar para amanhã'],
                ['action' => FollowUpAction::Complete, 'label' => 'Já fiz'],
            ],
            self::OverduePromise => [
                ['action' => FollowUpAction::OpenWhatsapp, 'label' => 'Sim, abrir no WhatsApp'],
                ['action' => FollowUpAction::RemindTomorrow, 'label' => 'Lembrar amanhã'],
                ['action' => FollowUpAction::Complete, 'label' => 'Já cumpriu'],
            ],
            self::StaleDeal => [
                ['action' => FollowUpAction::OpenWhatsapp, 'label' => 'Sim, retomar no WhatsApp'],
                ['action' => FollowUpAction::RemindInAWeek, 'label' => 'Ainda negociando — lembrar em 7 dias'],
                ['action' => FollowUpAction::MarkLost, 'label' => 'Não fechou — encerrar'],
            ],
            self::SilentDeal => [
                ['action' => FollowUpAction::OpenWhatsapp, 'label' => 'Sim, abrir no WhatsApp'],
                ['action' => FollowUpAction::RemindInThreeDays, 'label' => 'Lembrar em 3 dias'],
                ['action' => FollowUpAction::Dismiss, 'label' => 'Não faz sentido'],
            ],
        };
    }

    /**
     * Whether this question accepts that answer — what the controller checks,
     * because a button is not a permission.
     */
    public function accepts(FollowUpAction $action): bool
    {
        return collect($this->choices())->contains(fn (array $choice) => $choice['action'] === $action);
    }
}
