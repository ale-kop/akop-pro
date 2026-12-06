@php
    use App\Enums\AgendaEntryKind;
    use Illuminate\Support\Str;

    $tasks = $entries->where('kind', AgendaEntryKind::Task);
    $done = $tasks->where('done', true)->count();
@endphp

<div id="{{ $slotId }}" class="scroll-mt-1">
    {{-- Just "Agenda": what stood out in the conversations has a section of
         its own now ("Destaques", `x-customers.highlights`). --}}
    <div class="flex items-center gap-3">
        <x-section-title>Agenda</x-section-title>
        {{-- Only the tasks are counted: an event is never done, so folding the
             two into one fraction would show 2/5 on a week where nothing is
             outstanding. --}}
        @if ($tasks->isNotEmpty())
            <span class="text-xs text-faint">{{ $done }} de {{ $tasks->count() }} {{ $tasks->count() === 1 ? 'feita' : 'feitas' }}</span>
        @endif
    </div>

    @if ($entries->isEmpty())
        <p class="mt-3 text-sm text-muted">Nada na agenda.</p>
    @else
        <div class="mt-2 flex flex-col">
            @foreach ($entries as $entry)
                @php $isEvent = ! $entry->completable(); @endphp

                <form id="entry-{{ $entry->id }}-form" class="contents">
                    @csrf
                    @method('PATCH')
                </form>
                <form id="entry-{{ $entry->id }}-delete-form" class="contents">
                    @csrf
                    @method('DELETE')
                </form>
                @if ($entry->duplicateOf)
                    <form id="entry-{{ $entry->id }}-separate-form" class="contents">
                        @csrf
                        @method('PATCH')
                    </form>
                @endif

                {{-- A row opens the entry in #main-modal, where it is edited and
                     deleted (`EntryDetails`); the box finishes a task in place.
                     The same parts as the board's card and the home's row. --}}
                <div
                    data-entry-id="{{ $entry->id }}"
                    data-done="{{ $entry->done ? 'true' : 'false' }}"
                    class="group/entry relative flex items-start gap-2 border-t border-line py-2.5 text-sm leading-snug first:border-t-0 motion-safe:data-[just=done]:animate-entry-done motion-safe:data-[just=edited]:animate-entry-edited"
                >
                    <x-agenda.message-label :entry="$entry" class="right-0 top-1/2 -translate-y-1/2" />

                    {{-- An event has no checkbox at all, rather than a disabled
                         one: a control somebody cannot use is a question about
                         why, and there is no answer — the thing simply is not
                         completable. --}}
                    @if ($isEvent)
                        <span class="flex h-[1lh] w-4 shrink-0 items-center justify-center text-muted" aria-hidden="true">
                            <x-dynamic-component :component="'heroicon-o-'.$entry->kind->icon()" class="size-icon-xs" />
                        </span>
                    @else
                        <x-agenda.check :entry="$entry" :form="'entry-'.$entry->id.'-form'" :action="route('customers.agenda.toggle', [$customer, $entry])" />
                    @endif

                    <div class="min-w-0 grow">
                        <div class="flex min-w-0 items-baseline gap-2">
                            <x-forms.button
                                type="button"
                                variant="link"
                                class="static! block! min-w-0 flex-1 truncate! text-left! text-sm! font-normal! leading-snug! text-ink! no-underline! after:absolute after:inset-0 hover:text-accent! group-data-[done=true]/entry:text-faint! group-data-[done=true]/entry:line-through!"
                                data-ak-modal-open="main-modal"
                                data-ak-modal-url="{{ route('customers.agenda.show', [$customer, $entry]) }}"
                            >{{ $entry->title }}</x-forms.button>

                            @if ($entry->due_date)
                                <span @class([
                                    'shrink-0 text-xs',
                                    'text-faint' => $entry->done || $isEvent || $entry->due_date->isFuture() || $entry->dueWasGuessed(),
                                    'text-hot' => ! $entry->done && ! $isEvent && $entry->due_date->isToday() && ! $entry->dueWasGuessed(),
                                    'text-bad' => $entry->overdue(),
                                ])>
                                    @if ($entry->due_date->isToday())
                                        Hoje{{ $entry->time() ? ' '.$entry->time() : '' }}
                                    @else
                                        {{ $entry->whenLabel() }}
                                    @endif
                                </span>
                            @endif
                        </div>

                        {{-- The customer's quoted words only for whoever may read the message (`descriptionFor()`). --}}
                        @if ($entry->descriptionFor(auth()->user()))
                            <p class="mt-0.5 line-clamp-2 text-xs leading-snug text-muted">{{ $entry->descriptionFor(auth()->user()) }}</p>
                        @endif

                        {{-- Only an automatic entry says where it came from. A
                             salesperson knows what they wrote; a badge on every
                             row would bury the one row that needs it. --}}
                        @if ($entry->source->announced())
                            <span class="mt-1 inline-flex items-center gap-1 text-xs text-meta">
                                <x-heroicon-o-sparkles class="size-icon-xs" />
                                {{ $entry->source->label() }}
                            </span>
                        @endif

                        {{-- A question, not a verdict. The scan read this
                             commitment a second time and thinks it is already
                             written down; it is shown here — and only here,
                             never on the digest or the calendar — because this
                             is the screen where somebody can settle it. Both
                             answers are one tap and both are spelled out. Above
                             the row's own click area (`z-10`), like the box. --}}
                        @if ($entry->duplicateOf)
                            <div class="relative z-10 mt-1 flex flex-wrap items-baseline gap-x-2 gap-y-1 text-xs text-meta">
                                <span class="inline-flex items-center gap-1">
                                    <x-heroicon-o-document-duplicate class="size-icon-xs" />
                                    Parece repetir “{{ Str::limit($entry->duplicateOf->title, 60) }}”{{ $entry->duplicateOf->trashed() ? ', que foi apagada' : '' }}
                                </span>
                                <x-forms.button
                                    type="button"
                                    variant="link"
                                    class="text-xs! font-normal! text-meta! hover:text-ink!"
                                    data-ak-ajax="entry-{{ $entry->id }}-delete-form"
                                    data-ak-action="{{ route('customers.agenda.destroy', [$customer, $entry]) }}"
                                >É repetida, apagar</x-forms.button>
                                <x-forms.button
                                    type="button"
                                    variant="link"
                                    class="text-xs! font-normal! text-meta! hover:text-ink!"
                                    data-ak-ajax="entry-{{ $entry->id }}-separate-form"
                                    data-ak-action="{{ route('customers.agenda.separate', [$customer, $entry]) }}"
                                >São diferentes</x-forms.button>
                            </div>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    {{-- The form stays out of the way until somebody means to write, behind
         a link under the list — the way "Novo negócio" and "Nova atividade"
         are (owner, 2026-11-11). --}}
    <div class="mt-3">
        <x-forms.button type="button" variant="link" class="text-sm! no-underline!"
            data-ak-toggle="customer-{{ $customer->id }}-agenda-form" data-ak-toggle-classes="hidden flex">
            <x-heroicon-o-plus class="size-icon-xs!" />
            Nova tarefa ou evento
        </x-forms.button>
    </div>

    <form id="customer-{{ $customer->id }}-agenda-form" class="mt-2 hidden flex-col gap-2">
        @csrf

        {{-- The kind is decided before anything is typed, because it changes
             what the entry means rather than how it looks: one has to be
             finished and the other does not. `x-forms.segmented` emits the
             hidden input this posts. --}}
        <x-forms.segmented
            name="kind"
            label="Tipo"
            :active="AgendaEntryKind::Task->value"
            :options="collect(AgendaEntryKind::creatableCases())->map(fn ($case) => [
                'value' => $case->value,
                'label' => $case->label(),
                'icon' => $case->icon(),
            ])->all()"
            class="self-start"
        />

        <div class="flex flex-wrap items-center gap-2">
            <x-forms.input name="title" placeholder="Título…" class="grow" />
            <x-forms.input type="date" name="due_date" class="w-40 shrink-0" aria-label="Data" />
            <x-forms.input type="time" name="start_time" class="w-28 shrink-0" aria-label="Horário" />
            <x-forms.button
                variant="icon"
                class="shrink-0"
                data-ak-ajax="customer-{{ $customer->id }}-agenda-form"
                data-ak-action="{{ route('customers.agenda.store', $customer) }}"
            >
                <x-heroicon-o-plus />
            </x-forms.button>
        </div>

        <x-forms.textarea name="description" rows="2" placeholder="Detalhes (opcional)…" />
    </form>
</div>
