<div id="{{ $slotId }}">
    @if ($issuedUrl)
        {{-- Shown once: only the token's hash is kept, so this address cannot
             be shown again. --}}
        <div class="rounded-field border border-good-line bg-good-soft px-3 py-2.5 text-good-ink">
            <div class="text-sm font-semibold">Link criado. Copie e envie você mesmo.</div>
            <div class="mt-1 break-all font-mono text-xs">{{ $issuedUrl }}</div>
            <x-forms.button type="button" variant="link" class="mt-1.5" data-ak-copy-text="{{ $issuedUrl }}">Copiar link</x-forms.button>
            <p class="mt-1.5 text-xs">Ele não aparece de novo depois que esta janela fechar.</p>
        </div>
    @endif

    @if ($links->isNotEmpty())
        <div @class(['mt-5' => $issuedUrl])>
            <div class="text-xs font-semibold text-ink">Seus links ativos</div>

            {{-- One form for every row, as the company picker does: each button
                 carries which link in its own action. --}}
            <form id="conversation-share-revoke-form" class="contents">
                @csrf
                @method('DELETE')
            </form>

            <div class="mt-1">
                @foreach ($links as $link)
                    <div class="flex items-center gap-3 border-t border-line py-2.5 first:border-t-0">
                        <div class="min-w-0 flex-1 text-sm text-body">
                            {{ trans_choice(':count mensagem|:count mensagens', count($link->items), ['count' => count($link->items)]) }}
                            <span class="text-meta">· criado {{ $link->created_at->format('d/m \à\s H:i') }} · vale até {{ $link->expires_at->format('d/m \à\s H:i') }}</span>
                        </div>

                        <x-forms.button type="button" variant="link" class="shrink-0 hover:text-bad"
                            data-ak-ajax="conversation-share-revoke-form"
                            data-ak-action="{{ route('customers.shares.destroy', [$customer, $link]) }}">
                            Revogar
                        </x-forms.button>
                    </div>
                @endforeach
            </div>
        </div>
    @endif
</div>
