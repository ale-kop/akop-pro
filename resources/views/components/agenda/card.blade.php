@props(['entry', 'context', 'scope' => null, 'note' => null])

@php
    $customer = $entry->customer;
    $toggleForm = "agenda-entry-{$entry->id}-toggle";
@endphp

{{--
    One entry on the week's board: a white card on its day's tinted column,
    the title in the column's reading size and the customer under it.

    The marker — the box of a task, the hour or the calendar of an event — sits
    on the title's first line (`h-[1lh]`), not at the top of the card. The
    whole card opens the entry (the title's `after:` covers it), and the box
    stays above that, so finishing a task is one tap and never opens anything.
    `data-done` and `data-just` drive the look, so `agenda-entry.js` can show a
    tap at once and animate the row that comes back.
--}}
<div
    data-entry-id="{{ $entry->id }}"
    data-done="{{ $entry->done ? 'true' : 'false' }}"
    class="group/entry relative rounded-lane bg-surface p-3 text-sm leading-snug shadow-xs transition-shadow duration-300 hover:shadow-sm motion-safe:data-[just=done]:animate-entry-done motion-safe:data-[just=edited]:animate-entry-edited"
>
    <x-agenda.message-label :entry="$entry" class="right-1.5 top-1.5" />

    @if ($entry->completable())
        <form id="{{ $toggleForm }}" class="contents">
            @csrf
            @method('PATCH')
            <x-agenda.context-inputs :context="$context" />
        </form>
    @endif

    <div class="flex items-start gap-2">
        @if ($entry->completable())
            <x-agenda.check :entry="$entry" :form="$toggleForm" :action="route('customers.agenda.toggle', [$customer, $entry])" />
        @else
            <span class="flex h-[1lh] shrink-0 items-center text-accent" title="Evento">
                @if ($entry->time())
                    <span class="font-mono text-xs font-semibold">{{ $entry->time() }}</span>
                @else
                    <x-heroicon-o-calendar-days class="size-icon-xs" />
                @endif
            </span>
        @endif

        <div class="min-w-0 flex-1">
            <x-forms.button
                type="button"
                variant="link"
                class="static! inline! whitespace-normal! text-left! text-sm! font-medium! leading-snug! text-ink! no-underline! after:absolute after:inset-0 after:rounded-lane hover:text-ink! group-data-[done=true]/entry:text-faint! group-data-[done=true]/entry:line-through!"
                data-ak-modal-open="main-modal"
                data-ak-modal-url="{{ route('customers.agenda.show', [$customer, $entry, ...$context->toQuery()]) }}"
            >{{ $entry->title }}</x-forms.button>

            {{-- The note is coloured, not bold: bold beside the title made two
                 titles. --}}
            <div class="mt-1 flex min-w-0 items-center gap-1 text-xs text-muted">
                <span class="truncate">{{ $customer->name }}</span>
                @if ($note)
                    <span class="shrink-0 text-bad">· {{ $note }}</span>
                @endif
            </div>

            @if ($scope === App\Enums\CalendarScope::Team && $customer->assignedTo)
                <div class="truncate text-xs text-faint">{{ $customer->assignedTo->name }}</div>
            @endif
        </div>
    </div>
</div>
