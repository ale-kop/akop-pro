@php
    $context = \App\Support\Agenda\EntryContext::home();
@endphp

{{--
    The home's agenda (`App\View\Components\Profile\HomeAgenda`): a slot, so an
    entry opened here and finished, edited or deleted in the modal comes back as
    this list redrawn. A row opens the entry; the box finishes a task in place.
--}}
<div id="{{ $slotId }}" class="mt-12 grid gap-x-12 gap-y-10 md:grid-cols-2">
    {{-- weekly agenda --}}
    <section class="min-w-0">
        <div class="flex items-baseline justify-between gap-3">
            <x-section-title>Agenda da semana</x-section-title>
            <a href="{{ route('calendar.index') }}" class="shrink-0 text-sm font-semibold text-accent no-underline hover:text-accent-press">Calendário completo</a>
        </div>
        <div class="mt-4 flex flex-col">
            @forelse ($weeklyAgenda['items'] as $entry)
                @php
                    // An event is never overdue and never concluded: it
                    // happens, and then it has happened. Reading a past
                    // meeting as a debt is the one thing the two kinds must
                    // not have in common.
                    $whenLabel = match (true) {
                        $entry->done => 'Concluída',
                        ! $entry->completable() => ($entry->due_date->isToday() ? 'Hoje' : $entry->due_date->diffForHumans()),
                        // Nobody said this day, so neither "vence" nor "venceu" is true.
                        $entry->dueWasGuessed() => 'Sem prazo combinado',
                        $entry->due_date->isToday() => 'Vence hoje',
                        $entry->overdue() => 'Venceu ' . $entry->due_date->diffForHumans(),
                        default => 'Vence ' . $entry->due_date->diffForHumans(),
                    };
                @endphp
                <x-agenda.row :entry="$entry" :context="$context">
                    <span @class([
                        'font-medium',
                        'text-bad' => $entry->overdue(),
                        'text-hot-ink' => ! $entry->done && $entry->completable() && $entry->due_date->isToday() && ! $entry->dueWasGuessed(),
                    ])>{{ $whenLabel }}</span>
                    @if (! $entry->completable() && $entry->time())
                        · <span class="font-mono">{{ $entry->time() }}</span>
                    @endif
                </x-agenda.row>
            @empty
                <div class="py-3 text-sm text-muted">Nada previsto para esta semana.</div>
            @endforelse
        </div>
    </section>

    {{-- What the customers owe — the other half of the agenda. --}}
    <section class="min-w-0">
        <x-section-title>Me devem</x-section-title>
        <div class="mt-4 flex flex-col">
            @forelse ($owedToMe['items'] as $promise)
                <x-agenda.row :entry="$promise" :context="$context">
                    {{-- "Bianca enviar os documentos": who owes it, then what. --}}
                    <x-slot:heading><span class="font-semibold">{{ \Illuminate\Support\Str::before(\Illuminate\Support\Str::squish($promise->customer->name), ' ') }}</span> {{ \Illuminate\Support\Str::lcfirst($promise->title) }}</x-slot:heading>
                    @if ($promise->overdue())
                        <span class="font-medium text-bad">venceu {{ $promise->due_date->format('d/m') }}</span>
                    @elseif ($promise->due_date && ! $promise->dueWasGuessed())
                        <span>até {{ $promise->due_date->translatedFormat('D, d/m') }}</span>
                    @endif
                </x-agenda.row>
            @empty
                <div class="py-3 text-sm text-muted">Ninguém está te devendo nada agora.</div>
            @endforelse

            @if ($owedToMe['count'] > $owedToMe['items']->count())
                <div class="border-t border-line pt-3 text-xs text-muted">E mais {{ $owedToMe['count'] - $owedToMe['items']->count() }} no calendário.</div>
            @endif
        </div>
    </section>
</div>
