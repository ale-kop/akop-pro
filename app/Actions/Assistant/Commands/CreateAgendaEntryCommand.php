<?php

namespace App\Actions\Assistant\Commands;

use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Enums\AssistantIntent;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\User;
use App\Support\Assistant\Draft;
use App\Support\Assistant\DueDate;
use App\Support\Assistant\Moment;
use App\Support\Assistant\Reply;
use App\Support\Assistant\Written;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * "tarefa do João: mandar a proposta revisada sexta"
 * "evento do João: reunião quinta às 15h"
 *
 * One class for both kinds, because the only difference between them is the
 * word the salesperson opened with — everything else, from how the date is read
 * to what the reply says, is identical. Two subclasses rather than a `kind`
 * argument on one: `CommandRegistry::writer()` maps an intent to a *class*, and
 * a registry entry that had to also carry a constructor argument would be the
 * one place a third kind could be added without the `match` catching it.
 *
 * No Action behind it, and that is the project's own rule rather than a
 * shortcut: an Action wrapping a bare `create()` with no further logic is
 * overhead, and this class already *is* the single-purpose one. The row it
 * writes is the row `AgendaEntryController::store()` writes, under the same
 * ceilings `StoreAgendaEntryRequest` sets — so the phone and the screen cannot
 * come to accept different things.
 */
abstract class CreateAgendaEntryCommand implements WriteCommand
{
    /**
     * `agenda_entries.title` is a string column and the web form's rule says
     * 255. Truncating rather than refusing, because the reply echoes the title
     * back: a cut is visible, while "sua tarefa é comprida demais" is a wall
     * between somebody and the note they are trying to leave themselves.
     */
    private const MAX_TITLE = 255;

    abstract protected function kind(): AgendaEntryKind;

    abstract protected function intent(): AssistantIntent;

    public function draft(Customer $customer, ?string $payload, ?string $hint): ?Draft
    {
        $payload = Str::squish((string) $payload);

        if (blank($payload)) {
            return null;
        }

        // `Moment` and not `DueDate` alone: an hour can trail the date or lead
        // it, and running the two parsers in one fixed order silently answers
        // "sem horário" to half of what people say.
        [$title, $due, $time] = Moment::extract($payload);

        $title = Str::limit($title, self::MAX_TITLE, '');

        if (blank($title)) {
            return null;
        }

        return new Draft($this->intent(), $customer->getKey(), [
            'title' => $title,
            // Strings and not Carbons: this is about to spend ten minutes in a
            // JSON column waiting for somebody to answer "sim".
            'due_date' => $due?->toDateString(),
            'start_time' => $time,
        ]);
    }

    public function preview(Customer $customer, Draft $draft): string
    {
        return Reply::compose([
            $this->kind() === AgendaEntryKind::Event ? 'Criar este evento?' : 'Criar esta tarefa?',
            '',
            "👤 *{$customer->name}*",
            '📝 '.$draft->field('title'),
            $this->deadline($draft),
            '',
            'Responda *sim* ou *não*.',
        ]);
    }

    public function commit(User $seller, Customer $customer, Draft $draft): Written
    {
        $entry = $customer->agendaEntries()->create([
            'created_by' => $seller->getKey(),
            'kind' => $this->kind(),
            'title' => $draft->field('title'),
            'due_date' => $draft->field('due_date'),
            'start_time' => $draft->field('start_time'),
            'source' => AgendaEntrySource::Assistant,
        ]);

        return new Written(
            Reply::compose([
                sprintf('✅ %s para *%s*', $this->created(), $customer->name),
                $draft->field('title'),
                $this->deadline($draft),
                '',
                'Se não era isso, responda *desfazer*.',
            ], $customer),
            Written::AGENDA_ENTRY,
            $entry->getKey(),
        );
    }

    /**
     * "Tarefa criada" / "Evento criado".
     *
     * Written out rather than assembled from `AgendaEntryKind::label()` plus a
     * suffix: Portuguese agrees the participle with the noun's gender, and the
     * assembled form produced "Tarefa criadoa" — the kind of thing that reads
     * as a broken product to the only person who ever sees it.
     */
    private function created(): string
    {
        return $this->kind() === AgendaEntryKind::Event ? 'Evento criado' : 'Tarefa criada';
    }

    /**
     * Said out loud even when there is none, because "sem prazo" is the line
     * that tells somebody their "sexta" was not understood — and an entry dated
     * on a day nobody meant is exactly what this whole flow exists to avoid.
     * The hour rides on the same line for the same reason.
     */
    private function deadline(Draft $draft): string
    {
        $due = $draft->field('due_date');
        $time = $draft->field('start_time');

        if (! $due) {
            // An event with no date never gets here — `AgendaEntry` is happy to
            // hold one, but `CreateEventCommand::draft()` refuses to build it.
            return '📅 sem prazo'.($time ? " · 🕒 {$time}" : '');
        }

        return '📅 '.DueDate::describe(Carbon::parse($due)).($time ? " · 🕒 {$time}" : '');
    }
}
