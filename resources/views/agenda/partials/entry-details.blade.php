@php
    $viewer = auth()->user();
    $isTask = $entry->completable();
    $base = "agenda-entry-{$entry->id}-modal";
    $seller = $customer->assignedTo;
    $update = route('customers.agenda.update', [$customer, $entry]);
@endphp

{{--
    An agenda entry in #main-modal (`App\View\Components\Agenda\EntryDetails`).

    Title, day and details are edited where they are read (`x-forms.inline-edit`,
    PUT — the entry's PATCH is "concluir"), with no "Editar" to press first.
    A save redraws the screen underneath and the word beside the day
    (`EntryStatus`), never this modal, so the next field stays open. Every form
    carries the screen underneath (`context[…]`). What the server answers is
    said on the entry (`x-agenda.message-label`), not in a toast.
--}}
<div id="{{ $slotId }}">
    <x-dialog-header :eyebrow="$entry->kind->label()" />

    <div
        data-entry-id="{{ $entry->id }}"
        data-done="{{ $entry->done ? 'true' : 'false' }}"
        class="group/entry px-5 pb-5 pt-4 motion-safe:data-[just=done]:animate-entry-done motion-safe:data-[just=edited]:animate-entry-edited"
    >
        <x-forms.inline-edit
            name="title"
            :value="$entry->title"
            :action="$update"
            method="PUT"
            :form-id="$base.'-title'"
            aria-label="Editar título"
            placeholder="Sem título"
            data-ak-entry-edited="{{ $entry->id }}"
            class="font-display text-lg font-semibold leading-snug tracking-[-0.01em] text-ink"
        >
            <x-agenda.context-inputs :context="$context" />
        </x-forms.inline-edit>

        <dl class="mt-4 grid grid-cols-[auto_1fr] items-baseline gap-x-4 gap-y-2.5 text-sm">
            <dt class="text-muted">Quando</dt>
            <dd class="text-ink">
                <x-forms.inline-edit
                    type="date"
                    name="due_date"
                    :value="$entry->due_date?->toDateString()"
                    :display="$entry->dayLabel()"
                    :action="$update"
                    method="PUT"
                    :form-id="$base.'-day'"
                    aria-label="Editar a data"
                    placeholder="Sem data"
                    data-ak-entry-edited="{{ $entry->id }}"
                >
                    <x-agenda.context-inputs :context="$context" />
                </x-forms.inline-edit>
                <x-agenda.entry-status :entry="$entry" />
            </dd>

            <dt class="text-muted">Cliente</dt>
            <dd>
                <x-customers.link :customer="$customer" class="font-medium text-ink underline underline-offset-2 hover:text-accent">{{ $customer->name }}</x-customers.link>
            </dd>

            @if ($seller && $seller->id !== $viewer?->id)
                <dt class="text-muted">Vendedor</dt>
                <dd class="text-ink">{{ $seller->name }}</dd>
            @endif

            <dt class="text-muted">Detalhes</dt>
            <dd class="min-w-0 text-body">
                {{-- The customer's quoted words only for whoever may read the
                     message (`descriptionFor()`); a save keeps them for
                     whoever may (`keepingTheQuoteFrom()`). --}}
                <x-forms.inline-edit
                    multiline
                    name="description"
                    :value="$entry->descriptionFor($viewer)"
                    :action="$update"
                    method="PUT"
                    :form-id="$base.'-details'"
                    aria-label="Editar os detalhes"
                    placeholder="Adicionar detalhes"
                    data-ak-entry-edited="{{ $entry->id }}"
                >
                    <x-agenda.context-inputs :context="$context" />
                </x-forms.inline-edit>
            </dd>

            @if ($entry->source->announced())
                <dt class="text-muted">Origem</dt>
                <dd class="text-body">
                    <span class="inline-flex items-center gap-1">
                        <x-heroicon-o-sparkles class="size-icon-xs text-meta" />
                        {{ $entry->source->label() }}
                    </span>
                    @if ($historyUrl)
                        · <a href="{{ $historyUrl }}" class="text-muted underline underline-offset-2 hover:text-ink">ver no histórico</a>
                    @endif
                </dd>
            @endif
        </dl>

        @if ($isTask)
            <form id="{{ $base }}-toggle" class="contents">
                @csrf
                @method('PATCH')
                <x-agenda.context-inputs :context="$context" />
            </form>
        @endif
        <form id="{{ $base }}-delete" class="contents">
            @csrf
            @method('DELETE')
            <x-agenda.context-inputs :context="$context" />
        </form>

        <div class="relative mt-5 flex flex-wrap items-center gap-2 border-t border-line pt-4">
            {{-- On the rule above the buttons: the answer appears between what
                 was changed and the button that changed it. --}}
            <x-agenda.message-label :entry="$entry" class="-top-3 left-1/2 -translate-x-1/2" />

            @if ($isTask)
                <x-forms.button
                    :variant="$entry->done ? 'ghost' : 'primary'"
                    data-ak-ajax="{{ $base }}-toggle"
                    data-ak-action="{{ route('customers.agenda.toggle', [$customer, $entry]) }}"
                    data-ak-entry-toggle="{{ $entry->id }}"
                >
                    <x-heroicon-o-check />
                    {{ $entry->done ? 'Reabrir' : 'Concluir' }}
                </x-forms.button>
            @endif

            {{-- Two taps, because it cannot be taken back from here. --}}
            <x-forms.button type="button" variant="ghost" class="ml-auto hover:text-bad"
                data-ak-toggle="{{ $base }}-confirm" data-ak-toggle-classes="hidden">
                <x-heroicon-o-trash />
                Apagar
            </x-forms.button>
        </div>

        <div id="{{ $base }}-confirm" class="mt-3 hidden rounded-field border border-bad-line bg-bad-soft px-3 py-2.5 text-sm text-bad-ink">
            Apagar {{ $isTask ? 'esta tarefa' : 'este '.\Illuminate\Support\Str::lower($entry->kind->label()) }}?
            @if ($entry->source->announced())
                Ela não volta a ser criada a partir da mesma mensagem.
            @endif
            <div class="mt-2 flex gap-2">
                <x-forms.button variant="danger"
                    data-ak-ajax="{{ $base }}-delete"
                    data-ak-action="{{ route('customers.agenda.destroy', [$customer, $entry]) }}">
                    Sim, apagar
                </x-forms.button>
                <x-forms.button type="button" variant="ghost"
                    data-ak-toggle="{{ $base }}-confirm" data-ak-toggle-classes="hidden">
                    Cancelar
                </x-forms.button>
            </div>
        </div>
    </div>
</div>
