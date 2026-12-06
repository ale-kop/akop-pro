@props([
    'stages',
    'search' => '',
    'stage' => '',
    // On `/customers` the palette is the page; elsewhere it is the content of
    // #customer-palette. Only the height and the footer's hints differ.
    'inline' => false,
    // What the list is drawn for: the request's filters unless given — `[]`
    // under a customer's panel, whose query string is the timeline's.
    'filters' => null,
])

{{--
    The customer palette: a search, the list under the first letter of each
    name, and a preview of the highlighted one beside it (from `sm`; a phone
    opens the customer straight away). customer-palette.js drives it — the
    typing, the arrows, the preview — and choosing a row opens that customer
    in the side panel.

    One component in both places, because a second list would be a second
    answer to every question about the list.
--}}
@php
    $height = $inline ? 'sm:h-[min(40rem,calc(100dvh-17rem))]' : 'sm:h-[min(26rem,calc(100dvh-14rem))]';
@endphp

<div data-ak-customer-palette="{{ route('customers.index') }}" {{ $attributes->class('flex flex-col bg-surface') }}>
    {{-- One form around everything, so the search and the stage go out
         together. It is never submitted: Enter opens the highlighted row. --}}
    <form data-palette-form role="search" class="flex min-h-0 flex-col">
        <div class="border-b border-line p-3">
            <x-forms.input
                name="filter[search]"
                icon="magnifying-glass"
                placeholder="Buscar cliente pelo nome…"
                value="{{ $search }}"
                autocomplete="off"
                aria-label="Buscar cliente pelo nome"
                role="combobox"
                aria-expanded="true"
                aria-autocomplete="list"
                aria-controls="{{ \App\View\Components\Customers\CustomerList::SLOT_ID }}"
                data-palette-input
            />
        </div>

        <div class="flex min-h-0 divide-x divide-line">
            <div data-palette-scroll @class([
                'min-w-0 flex-1 scroll-pt-10 overflow-y-auto overscroll-contain pb-2',
                'max-h-[calc(100dvh-14rem)]' => ! $inline,
                $height,
            ])>
                <x-customers.customer-list :filters="$filters" />
            </div>

            <div data-palette-preview data-loading="false" @class([
                'hidden w-[46%] flex-none flex-col overflow-y-auto transition-opacity duration-150 data-[loading=true]:opacity-60 sm:flex',
                $height,
            ])></div>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-t border-line bg-raised px-3 py-2.5 text-xs text-muted">
            {{-- The step belongs to the negotiation: this asks "who has a deal
                 here?" (CustomerList::query()). --}}
            <div class="w-full sm:w-52">
                <x-forms.select name="filter[stage]" aria-label="Etapa do negócio" class="h-8! text-xs!" data-palette-stage>
                    <option value="">Todas as etapas</option>
                    @foreach ($stages as $value => $label)
                        <option value="{{ $value }}" @selected((string) $stage === (string) $value)>{{ $label }}</option>
                    @endforeach
                </x-forms.select>
            </div>

            @php
                $key = 'inline-flex h-5 min-w-5 items-center justify-center rounded-[5px] border border-line-2 bg-surface px-1 font-sans text-xs font-semibold text-body';

                // customer-palette.js answers ⌘K and Ctrl+K alike; the hint
                // names the one this keyboard has. Every Mac browser — and an
                // iPad, whose keyboard uses ⌘ too — says "Macintosh"; Windows
                // and Linux never do.
                $shortcut = str_contains((string) request()->userAgent(), 'Macintosh') ? '⌘K' : 'Ctrl K';
            @endphp
            <div class="hidden flex-wrap items-center gap-x-3 gap-y-1 sm:flex">
                <span class="inline-flex items-center gap-1"><kbd class="{{ $key }}">↑</kbd><kbd class="{{ $key }}">↓</kbd> navegar</span>
                <span class="inline-flex items-center gap-1"><kbd class="{{ $key }}">Enter</kbd> abrir</span>
                @if ($inline)
                    <span class="inline-flex items-center gap-1"><kbd class="{{ $key }}">{{ $shortcut }}</kbd> de qualquer tela</span>
                @else
                    <span class="inline-flex items-center gap-1"><kbd class="{{ $key }}">Esc</kbd> fechar</span>
                @endif
            </div>
        </div>
    </form>

    {{-- What the preview pane shows when there is nothing to preview, and when
         a preview could not be loaded. Templates, so the words live here with
         the rest of the palette rather than in the script. --}}
    <template data-palette-preview-empty>
        <div class="m-auto px-6 text-center text-sm text-muted">Escolha um cliente para ver aqui.</div>
    </template>
    <template data-palette-preview-failed>
        <div class="m-auto px-6 text-center text-sm text-muted">Não foi possível carregar a prévia.</div>
    </template>
</div>
