@props(['entry', 'form', 'action'])

{{--
    The box that finishes a task, anywhere a task is listed.

    It reads its state from the nearest `group/entry` (`data-done`), not from
    a class of its own, so `agenda-entry.js` can flip it the instant it is
    pressed — before the answer comes back — and the new row it comes back as
    plays the check landing (`data-just="done"`). Sits on the title's first
    line (`h-[1lh]`), above the card's own click area (`z-10`).
--}}
<label
    {{ $attributes->class('relative z-10 flex h-[1lh] w-4 shrink-0 cursor-pointer items-center hover:opacity-80') }}
    data-ak-ajax="{{ $form }}"
    data-ak-action="{{ $action }}"
    data-ak-entry-toggle="{{ $entry->id }}"
    aria-label="{{ $entry->done ? 'Reabrir' : 'Concluir' }} {{ $entry->title }}"
>
    <input type="checkbox" @checked($entry->done) class="sr-only">
    <span class="relative h-4 w-4 shrink-0">
        <span class="absolute inset-0 rounded-[5px] border-[1.6px] border-line-2 bg-surface transition-all duration-200 ease-[cubic-bezier(.32,.72,0,1)] group-data-[done=true]/entry:border-accent group-data-[done=true]/entry:bg-accent"></span>
        <x-heroicon-o-check class="absolute inset-0 m-auto h-3 w-3 scale-50 text-white opacity-0 transition-all duration-200 ease-[cubic-bezier(.32,.72,0,1)] group-data-[done=true]/entry:scale-100 group-data-[done=true]/entry:opacity-100 motion-safe:group-data-[just=done]/entry:animate-entry-check" />
    </span>
</label>
