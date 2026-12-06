@php
    $filterUrl = route('calendar.index');
    // Every card opens the entry with this, so what is done in the modal comes
    // back as this board, for this week and this scope (`EntryContext`).
    $context = \App\Support\Agenda\EntryContext::board($week, $scope);
    $navigate = fn (string $target) => json_encode([
        'formId' => 'calendar-filter-form',
        'url' => $filterUrl,
        'setFilters' => ['filter[week]' => $target],
    ]);
@endphp

<div id="{{ $slotId }}" class="flex h-full min-h-0 flex-col">
    {{-- The whole navigator is one filter form: the scope toggle emits a hidden
         input, the arrows write the week into the date field, and
         `execute-filters.js` mirrors both into the address bar — so a week
         somebody navigated to is a URL they can send to somebody else.

         It re-renders with the board, which is what keeps the arrows pointing
         at the neighbours of the week actually on screen. --}}
    {{-- No rules above or below: two hairlines right under the title read as
         a table head. The week is the subject, on the left, with the arrows
         beside it and no frame of their own — a boxed button over a pastel
         board outweighed the column heads. --}}
    <form id="calendar-filter-form" class="flex shrink-0 flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-0.5">
            <x-forms.button
                type="button"
                variant="icon"
                class="h-8! w-8! border-0! bg-transparent!"
                aria-label="Semana anterior"
                data-ak-filters="{{ $navigate($week->previous()->start->toDateString()) }}"
            >
                <x-heroicon-o-chevron-left />
            </x-forms.button>

            {{-- The label is the week picker: the date input is kept zero-width
                 inside it, so clicking the words opens the browser's own. --}}
            <label class="flex cursor-pointer items-center gap-1.5 rounded-field px-1.5 py-0.5 text-sm font-semibold text-ink hover:bg-raised" title="Escolher a semana">
                <span>{{ $week->label() }}</span>
                <x-heroicon-o-chevron-down class="size-icon-xs text-faint" />
                <span class="sr-only">Escolher a semana</span>
                <input
                    type="date"
                    name="filter[week]"
                    value="{{ $week->start->toDateString() }}"
                    class="w-0 opacity-0"
                    aria-label="Semana"
                    data-ak-filters="{{ json_encode(['formId' => 'calendar-filter-form', 'url' => $filterUrl, 'event' => 'change']) }}"
                >
            </label>

            <x-forms.button
                type="button"
                variant="icon"
                class="h-8! w-8! border-0! bg-transparent!"
                aria-label="Próxima semana"
                data-ak-filters="{{ $navigate($week->next()->start->toDateString()) }}"
            >
                <x-heroicon-o-chevron-right />
            </x-forms.button>

            @unless ($week->isCurrent())
                <x-forms.button
                    type="button"
                    variant="link"
                    class="ml-2.5 text-sm! no-underline!"
                    data-ak-filters="{{ $navigate(now()->toDateString()) }}"
                >
                    Esta semana
                </x-forms.button>
            @endunless
        </div>

        <x-forms.segmented
            name="filter[scope]"
            label="Agenda de quem"
            :active="$scope->value"
            :options="collect(App\Enums\CalendarScope::cases())->map(fn ($case) => ['value' => $case->value, 'label' => $case->label()])->all()"
            data-ak-filters="{{ json_encode(['formId' => 'calendar-filter-form', 'url' => $filterUrl, 'event' => 'segmented:change']) }}"
        />
    </form>

    {{-- Same shape as the "Meus clientes" kanban: a row of peer columns that
         scrolls sideways rather than wrapping. Fixed-width like that board's
         too — a column wide enough to read a task title in two lines is worth
         more than seven of them squeezed on screen at once. --}}
    <div class="mt-4 flex min-h-0 flex-1 gap-2.5 overflow-x-auto pb-2">
        {{-- Each column is one hue (MeisterTask's board, the owner's
             reference), its colour the browser's to pick
             (`x-agenda.lane`, `agenda-lanes.js`). --}}

        {{-- What is past its day and not finished, in front of the week and
             only with the current one (`CalendarService::overdue()`): each
             debt shows once, here, rather than on the day it slipped from. --}}
        @if ($overdue->isNotEmpty())
            <x-agenda.lane column="late" title="Atrasadas" icon="clock" :count="$overdue->count()">
                @foreach ($overdue as $entry)
                    <x-agenda.card :entry="$entry" :context="$context" :scope="$scope" :note="'venceu '.$entry->due_date->format('d/m')" />
                @endforeach
            </x-agenda.lane>
        @endif

        @foreach ($days as $day)
            @php
                $date = $day['date'];
                $past = $date->isPast() && ! $date->isToday();
            @endphp

            <x-agenda.lane
                :column="App\Enums\LaneColor::column($date)"
                :title="App\Support\Week::weekdayShort($date)"
                :date="$date->format('d/m')"
                :count="$day['entries']->count()"
                :today="$date->isToday()"
                :past="$past"
            >
                @foreach ($day['entries'] as $entry)
                    @php
                        // Only a task goes red, and only on a past week: in
                        // this one it is in "Atrasadas". An event whose day
                        // has passed is not a debt, nor a day the scan filled in.
                        $late = $entry->completable() && ! $entry->done && $past && ! $entry->dueWasGuessed();
                    @endphp
                    <x-agenda.card :entry="$entry" :context="$context" :scope="$scope" :note="$late ? 'atrasada' : null" />
                @endforeach

            </x-agenda.lane>
        @endforeach
    </div>
</div>
