@props(['entry', 'context'])

@php
    $customer = $entry->customer;
    $toggleForm = "agenda-entry-{$entry->id}-toggle";
@endphp

{{--
    One entry as a row of a list (the home). Same parts as the board's card
    (`x-agenda.card`): the marker on the title's line, the whole row opening
    the entry, the box finishing a task in place. The slot is the line under
    the title, after the customer; `heading` replaces the title's words.
--}}
<div
    data-entry-id="{{ $entry->id }}"
    data-done="{{ $entry->done ? 'true' : 'false' }}"
    class="group/entry relative flex items-start gap-3 rounded-field border-t border-line py-3 text-sm leading-snug first:border-t-0 motion-safe:data-[just=done]:animate-entry-done motion-safe:data-[just=edited]:animate-entry-edited"
>
    <x-agenda.message-label :entry="$entry" class="right-0 top-1/2 -translate-y-1/2" />

    @if ($entry->completable())
        <form id="{{ $toggleForm }}" class="contents">
            @csrf
            @method('PATCH')
            <x-agenda.context-inputs :context="$context" />
        </form>
        <x-agenda.check :entry="$entry" :form="$toggleForm" :action="route('customers.agenda.toggle', [$customer, $entry])" />
    @else
        <span class="flex h-[1lh] w-4 shrink-0 items-center justify-center text-faint" title="Evento">
            <x-dynamic-component :component="'heroicon-o-'.$entry->kind->icon()" class="size-icon-xs" />
        </span>
    @endif

    <div class="min-w-0 flex-1">
        <x-forms.button
            type="button"
            variant="link"
            class="static! inline! whitespace-normal! text-left! text-sm! font-medium! leading-snug! text-ink! no-underline! after:absolute after:inset-0 after:rounded-field hover:text-accent! group-data-[done=true]/entry:text-faint! group-data-[done=true]/entry:line-through!"
            data-ak-modal-open="main-modal"
            data-ak-modal-url="{{ route('customers.agenda.show', [$customer, $entry, ...$context->toQuery()]) }}"
        >{{-- One span: the button's label is `inline-flex`, so a heading of a
             bold name plus loose words ("Bianca enviar…") would otherwise be
             two flex items — the name a fixed column, the words squeezed
             beside it on a phone instead of wrapping under it. --}}<span data-entry-heading>{{ $heading ?? $entry->title }}</span></x-forms.button>
        <div class="mt-0.5 text-xs text-muted">
            {{ $customer->name }}@if ($slot->isNotEmpty()) · {{ $slot }}@endif
        </div>
    </div>
</div>
