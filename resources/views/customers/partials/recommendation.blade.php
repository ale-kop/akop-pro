@php
    use App\Enums\InteractionType;
    use App\Enums\RecommendationVerdict;

    $verdict = $advice?->verdict;
    // The accent is spent on the one verdict that asks for something. "Esperar"
    // is a correct answer, not a warning, and colouring it would teach people
    // to read silence as a problem to fix.
    $prominent = $verdict?->actionable() ?? false;
@endphp

<div id="{{ $slotId }}" class="scroll-mt-1">
    <div class="flex items-center justify-between gap-3">
        <div>
            <x-section-title>O que fazer agora</x-section-title>
            @if ($advice)
                <div class="mt-0.5 text-xs text-faint">A partir do histórico, da agenda e do perfil deste cliente</div>
            @endif
        </div>

        <form id="customer-{{ $customer->id }}-recommendation-form" class="contents">
            @csrf
        </form>
        {{-- A link beside the title, as on every section here: a framed button
             on each heading turned the page back into a stack of boxes. The
             first evaluation is the exception — it is the one thing to do. --}}
        <x-forms.button
                        type="button"
                        :variant="$advice ? 'link' : 'ghost'"
                        :class="$advice ? 'shrink-0 text-xs! font-normal! text-muted! no-underline! hover:text-ink!' : 'shrink-0 text-xs'"
                        data-ak-ajax="customer-{{ $customer->id }}-recommendation-form"
                        data-ak-action="{{ route('customers.recommendation.store', $customer) }}">
            {{ $advice ? 'Reavaliar' : 'Avaliar' }}
        </x-forms.button>
    </div>

    @if (!$advice)
        <div class="mt-3 flex items-center gap-3 rounded-field border border-accent-line bg-accent-soft px-4 py-3">
            <x-heroicon-o-sparkles class="size-icon shrink-0 text-accent" />
            <p class="text-sm text-body">Leio o que já aconteceu com este cliente e digo se vale falar agora — e o que
                dizer. Às vezes a resposta é esperar.</p>
        </div>
    @else
        {{-- The one moment of weight on the page (frontend.md): a rule on the
             left and the accent fill, only when the verdict asks for something.
             Any other verdict is a plain line with its icon. --}}
        <div @class([
            'mt-3 px-4 py-3',
            'rounded-r-field border-l-[3px] border-accent bg-accent-soft' => $prominent,
            'rounded-field bg-raised' => !$prominent,
        ])>
            <div @class(['flex items-center gap-2', 'text-accent-ink' => $prominent, 'text-ink' => !$prominent])>
                <x-dynamic-component :component="'heroicon-o-'.$verdict->icon()" class="size-icon shrink-0" />
                <span class="text-sm font-semibold">{{ $verdict->label() }}</span>
            </div>

            @if ($advice->because)
                <p @class(['mt-2 text-sm leading-relaxed', 'text-accent-ink' => $prominent, 'text-body' => !$prominent])>
                    {{ $advice->because }}
                    {{-- The reading points at the line it came from, so it can be opened
                         instead of believed. --}}
                    @if ($advice->interactionId)
                        <a href="{{ \App\View\Components\Customers\Timeline::historyUrl($customer, $advice->interactionId) }}"
                           data-ak-history-link="interaction-{{ $advice->interactionId }}"
                           class="whitespace-nowrap text-xs text-inherit underline underline-offset-2 opacity-80 hover:opacity-100">ver
                            no histórico</a>
                    @endif
                </p>
            @endif

            @if ($advice->until)
                <p class="mt-2 text-sm text-body"><span class="font-semibold text-ink">Aguardando:</span>
                    {{ $advice->until }}</p>
            @endif
        </div>

        @if ($advice->opening)
            @php
                // Only on WhatsApp, and only with a number to point at. The link
                // opens a chat, so offering it under advice to telephone would
                // move the conversation to a channel nobody chose — and the
                // channel is a decision the reading already made.
                //
                // It carries the opening as prefilled text and stops there: the
                // salesperson's own app does the sending, which is what keeps
                // the message native (free after 2026-10-01) instead of a Cloud
                // API send AKOP Pro would be billed for. See
                // `Customer::whatsappUrl()`.
                $sendUrl = $advice->channel === InteractionType::WhatsApp
                    ? $customer->whatsappUrl($advice->opening)
                    : null;
            @endphp

            <div class="mt-4">
                <div class="flex items-center justify-between gap-3">
                    <div class="text-sm font-semibold text-ink">Como abrir · {{ $advice->channel?->label() }}</div>
                    <x-forms.button type="button" variant="link"
                            class="shrink-0 text-xs! font-normal! text-muted! hover:text-ink!"
                            data-ak-copy-text="{{ $advice->opening }}">Copiar</x-forms.button>
                </div>
                {{-- A quotation, not a box: the words are what is offered. --}}
                <p class="mt-2 border-l-[3px] border-line-2 py-0.5 pl-4 text-sm leading-relaxed text-ink">
                    {{ $advice->opening }}</p>

                @if ($sendUrl)
                    {{-- A new tab: replacing the current page would take the
                         salesperson off the customer they are reading. The
                         one button of the section — it is the act the whole
                         reading leads to. --}}
                    <x-forms.button :href="$sendUrl" target="_blank" rel="noopener noreferrer" class="mt-3">
                        <x-heroicon-o-paper-airplane />
                        Abrir a conversa com esta mensagem
                    </x-forms.button>
                @endif
            </div>
        @endif

        @if ($advice->offer || $advice->avoid)
            {{-- The labels carry the tone, as "Destaques" do: green for what
                 to put forward, red for what to hold back. --}}
            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                @if ($advice->offer)
                    <div>
                        <div class="text-xs font-bold uppercase tracking-[0.04em] text-good-ink">O que oferecer</div>
                        <p class="mt-1 text-sm leading-relaxed text-body">{{ $advice->offer }}</p>
                    </div>
                @endif
                @if ($advice->avoid)
                    <div>
                        <div class="text-xs font-bold uppercase tracking-[0.04em] text-bad-ink">Evitar</div>
                        <p class="mt-1 text-sm leading-relaxed text-body">{{ $advice->avoid }}</p>
                    </div>
                @endif
            </div>
        @endif
    @endif
</div>
