{{--
    The header's left side in a customer's panel. `customer-identity.js` sets
    `data-stuck` and `data-open` on the header (`group/identity`), never on
    this element, so both survive this slot being redrawn.

    "Cliente" and the name share one grid cell, so swapping them moves nothing
    else in the header. Hidden halves are `invisible`, which also takes them
    out of the tab order. The details are positioned against the header (the
    nearest positioned ancestor) and drop over the content rather than pushing
    it down, so opening them never moves what is being read.
--}}
<div id="{{ $slotId }}" class="grid min-w-0">
    <div class="truncate self-center text-xs font-semibold uppercase tracking-[0.08em] text-accent transition duration-200 [grid-area:1/1] motion-reduce:transition-none group-data-[stuck=true]/identity:invisible group-data-[stuck=true]/identity:-translate-y-1.5 group-data-[stuck=true]/identity:opacity-0">
        Cliente
    </div>

    <x-forms.button type="button" variant="menu" data-identity-toggle
        aria-expanded="false" aria-controls="customer-identity-details"
        class="invisible -ml-2.5 w-auto! max-w-full translate-y-2 self-center opacity-0 transition duration-200 [grid-area:1/1] hover:bg-accent-soft! motion-reduce:transition-none [&_[data-label]]:min-w-0 group-data-[stuck=true]/identity:visible group-data-[stuck=true]/identity:translate-y-0 group-data-[stuck=true]/identity:opacity-100">
        <x-avatar :src="$customer->avatarUrl()" :initials="$customer->initials()" class="h-8 w-8 text-xs" />
        <span class="truncate font-display text-base font-semibold text-ink">{{ $customer->name ?: 'Sem nome' }}</span>
        @if (filled($facts['Empresa'] ?? null))
            <span class="hidden truncate font-normal text-muted @2xl/panel:inline">{{ $facts['Empresa'] }}</span>
        @endif
        <x-heroicon-o-chevron-down class="shrink-0 transition-transform duration-200 group-data-[open=true]/identity:rotate-180" />
    </x-forms.button>

    <div id="customer-identity-details"
        class="invisible absolute inset-x-0 top-full z-20 -translate-y-1 border-b border-line bg-surface opacity-0 shadow-[0_16px_30px_-14px_rgba(26,26,46,.22)] transition duration-200 motion-reduce:transition-none group-data-[open=true]/identity:visible group-data-[open=true]/identity:translate-y-0 group-data-[open=true]/identity:opacity-100">
        <div class="px-5 pb-5 pt-4 sm:px-8">
            @if ($thread)
                <div class="text-sm text-muted">Conversa com um colega da equipe. Só você vê.</div>
            @else
                <div class="text-sm text-muted">
                    {{ collect([$customer->assignedTo?->name, $openDeals])->filter()->join(' · ') }}
                </div>

                @if ($facts)
                    <dl class="mt-3 grid grid-cols-1 gap-x-6 gap-y-2.5 @xl/panel:grid-cols-2 @4xl/panel:grid-cols-4">
                        @foreach ($facts as $label => $value)
                            <div class="min-w-0">
                                <dt class="text-xs text-muted">{{ $label }}</dt>
                                <dd class="truncate text-sm font-medium text-ink">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif

                <div class="mt-4 flex flex-wrap gap-2">
                    @if ($whatsappUrl)
                        <x-forms.button variant="ghost" :href="$whatsappUrl" target="_blank" rel="noopener noreferrer"
                            class="border-good-line! bg-good-soft! text-good-ink! hover:bg-good-line!">
                            <x-heroicon-o-chat-bubble-oval-left />
                            WhatsApp
                        </x-forms.button>
                    @endif
                    <x-forms.button type="button" variant="ghost"
                        data-ak-copy-text="{{ route('customers.show', $customer) }}"
                        data-ak-copy-message="Link do cliente copiado.">
                        <x-heroicon-o-link />
                        Copiar link
                    </x-forms.button>
                </div>
            @endif
        </div>
    </div>
</div>
