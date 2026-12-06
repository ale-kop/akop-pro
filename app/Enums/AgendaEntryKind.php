<?php

namespace App\Enums;

use App\Models\AgendaEntry;

/**
 * The things that sit on a salesperson's agenda.
 *
 * A **task** is something to do, and it is not finished until somebody says so —
 * a proposal to send, a call to make. An **event** is something that happens at
 * a moment and is over when the moment passes — a meeting, a visit. Ticking off
 * a meeting that already happened is busywork, and a meeting left unticked reads
 * as an overdue commitment when it is nothing of the sort.
 *
 * A **promise** is the one the salesperson does not owe: something the
 * *customer* said they would do. It is a separate kind rather than a task with a
 * flag because the two answer different questions — "o que eu devo" and "o que
 * me devem" are two lists, and mixing them is how both stop being read. What it
 * shares with a task is that it can be kept, which is `completable()`.
 *
 * Two rules split them, and neither is cosmetic. `completable()` decides whether
 * "concluída" means anything. `creatable()` decides whether a person may write
 * one: a promise is evidence of something somebody *said*, carrying the sentence
 * that proves it, so one typed into a form would be a promise nobody made.
 * Everything else — a customer, a day, an optional hour, a description — all
 * three share, which is why they share a table.
 */
enum AgendaEntryKind: string
{
    case Task = 'task';

    case Event = 'event';

    /** Something the customer committed to, read out of their own words. */
    case Promise = 'promise';

    /**
     * Whether "concluída" means anything for this kind.
     *
     * Three readers, and they have to agree: the panel decides whether to draw a
     * checkbox, `AgendaEntryController::toggle()` enforces it — a button is not
     * a permission — and the database refuses it outright through the
     * `agenda_entries_events_are_never_done` check constraint.
     */
    public function completable(): bool
    {
        return $this !== self::Event;
    }

    /**
     * Whether a person may write one of these by hand.
     *
     * A promise is not a kind of note — it is a record that the customer said
     * something, and it carries the sentence that proves it plus the
     * `interaction_id` of the message it came from. Typed into the form both
     * would be empty, and the entry would assert a commitment on a customer's
     * behalf with nothing behind it. `RecordPendingRequests` is the only writer.
     *
     * Two readers, and they have to agree for the same reason `completable()`
     * gives: the agenda's kind picker offers these, and
     * `StoreAgendaEntryRequest` refuses the rest — a form that does not show an
     * option is not a rule, since the assistant posts to the same validator.
     */
    public function creatable(): bool
    {
        return $this !== self::Promise;
    }

    public function label(): string
    {
        return match ($this) {
            self::Task => 'Tarefa',
            self::Event => 'Evento',
            self::Promise => 'Promessa',
        };
    }

    /**
     * Heroicon (outline), for the places that show a kind without room for a
     * word.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Task => 'check-circle',
            self::Event => 'calendar-days',
            self::Promise => 'hand-raised',
        };
    }

    /**
     * The kinds a person may choose between.
     *
     * @return array<int, self>
     */
    public static function creatableCases(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $kind) => $kind->creatable(),
        ));
    }

    /**
     * The kinds an unmet deadline carries into today.
     *
     * The list half of `completable()`, for the queries that need it as a
     * column filter rather than as a question about one row —
     * {@see AgendaEntry::scopeOnTheDayOf()} is the caller.
     *
     * **It exists so that no query spells the kinds out.** The day scope was
     * written as `kind = task or kind = event` when those were the only two,
     * and adding a third changed no line it could be seen from: promises were
     * written by the scan, shown on the calendar, and silently filtered out of
     * the 07:00 digest — the one place the product speaks first. A rule derived
     * from `completable()` could not have been left behind that way.
     *
     * @return array<int, self>
     */
    public static function completableCases(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $kind) => $kind->completable(),
        ));
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::creatableCases())
            ->mapWithKeys(fn (self $kind) => [$kind->value => $kind->label()])
            ->all();
    }
}
