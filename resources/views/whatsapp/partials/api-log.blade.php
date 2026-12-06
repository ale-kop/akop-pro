<div id="{{ $slotId }}" class="rounded-card border border-line bg-surface p-card">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="min-w-0 flex-[1_1_15rem]">
            <div class="font-display text-lg font-semibold tracking-[-0.01em] text-ink">Chamadas à Graph API</div>
            <p class="mt-1 text-sm text-muted">
                Endpoint, payload e resposta crua da Meta — é o que o revisor precisa ver na tela.
            </p>
        </div>

        @if ($entries->isNotEmpty())
            <form id="whatsapp-clear-log-form">@csrf</form>
            <x-forms.button type="button" variant="ghost" data-ak-ajax="whatsapp-clear-log-form"
                data-ak-action="{{ route('whatsapp.demo.log.clear') }}">
                <x-heroicon-o-trash />
                Limpar
            </x-forms.button>
        @endif
    </div>

    @if ($entries->isEmpty())
        <div class="mt-4 rounded-field border border-dashed border-line-2 px-4 py-6 text-center text-sm text-faint">
            Nenhuma chamada ainda nesta sessão.
        </div>
    @else
        <div class="mt-4 flex flex-col gap-3">
            @foreach ($entries as $entry)
                <div class="rounded-field border border-line-2 bg-raised px-4 py-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <span @class([
                            'inline-flex items-center gap-1.5 rounded-field px-2 py-0.5 font-mono text-xs font-bold uppercase tracking-[0.08em]',
                            'bg-good-soft text-good' => $entry['ok'],
                            'bg-bad-soft text-bad' => ! $entry['ok'],
                        ])>
                            {{ $entry['ok'] ? 'OK' : 'Erro' }}
                        </span>
                        <span class="text-sm font-semibold text-ink">{{ $entry['label'] }}</span>
                        <span class="font-mono text-xs text-meta">{{ $entry['at'] }}</span>
                    </div>

                    <div class="mt-2 overflow-x-auto">
                        <code class="whitespace-pre font-mono text-xs text-body">{{ $entry['endpoint'] }}</code>
                    </div>

                    <div class="mt-2 grid gap-2 md:grid-cols-2">
                        <div class="overflow-x-auto rounded-field border border-line bg-surface p-3">
                            <div class="mb-1 font-mono text-xs uppercase tracking-[0.08em] text-meta">Request</div>
                            <pre class="whitespace-pre font-mono text-xs text-body">{{ json_encode($entry['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                        </div>
                        <div class="overflow-x-auto rounded-field border border-line bg-surface p-3">
                            <div class="mb-1 font-mono text-xs uppercase tracking-[0.08em] text-meta">Response</div>
                            <pre class="whitespace-pre font-mono text-xs text-body">{{ json_encode($entry['response'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</div>
