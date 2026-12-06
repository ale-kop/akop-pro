@props([
    // The small accent label above the title — "Equipe", "Cliente".
    'eyebrow' => null,
    // What the × closes: `modal` (#main-modal) or `panel` (#side-panel).
    'closes' => 'modal',
])

{{--
    The top of everything loaded into #main-modal or #side-panel: a title, an
    optional eyebrow and the close button.

    One copy, because six had grown apart: the panels drew a bare 32px × and
    the modals an `x-forms.button` one, for the same act. It is also what
    `inline-message.js` finds as the content's first child and inserts its
    message bar after, so the shape is load-bearing.
--}}
<div {{ $attributes->class('flex items-center justify-between gap-3 border-b border-line px-5 py-4') }}>
    {{-- `lead`: something to draw here instead of the eyebrow and the title
         — a customer's panel puts the customer's name in it once the name
         at the top has scrolled away (x-customers.identity-bar). --}}
    @isset($lead)
        <div class="min-w-0 flex-1">{{ $lead }}</div>
    @else
    <div class="min-w-0">
        @if ($eyebrow)
            {{-- Truncated: the actions beside the × (a customer's section
                 pill) can leave a narrow phone little room for it. --}}
            <div class="truncate text-xs font-semibold uppercase tracking-[0.08em] text-accent">{{ $eyebrow }}</div>
        @endif
        @if ($slot->isNotEmpty())
            <h2 @class(['font-display text-base font-semibold tracking-[-0.01em] text-ink', 'mt-0.5' => $eyebrow])>{{ $slot }}</h2>
        @endif
    </div>
    @endisset

    {{-- `actions`: anything that sits beside the × — the customer panel's
         "copy link". --}}
    <div class="flex shrink-0 items-center gap-2">
        {{ $actions ?? '' }}

        @if ($closes === 'panel')
            <x-forms.button type="button" variant="icon" class="shrink-0" data-ak-panel-close aria-label="Fechar">
                <x-heroicon-o-x-mark />
            </x-forms.button>
        @else
            <x-forms.button type="button" variant="icon" class="shrink-0" data-close aria-label="Fechar">
                <x-heroicon-o-x-mark />
            </x-forms.button>
        @endif
    </div>
</div>
