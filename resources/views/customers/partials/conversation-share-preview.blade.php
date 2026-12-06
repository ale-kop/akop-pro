<div id="{{ $slotId }}">
    @if ($rows === null)
        <p class="text-sm text-faint">Escolha o período e veja a prévia antes de gerar o link.</p>
    @elseif ($rows->isEmpty())
        <p class="text-sm text-muted">Nenhuma mensagem sua com {{ $customer->name }} nesse período.</p>
    @else
        <div class="text-xs font-semibold text-ink">
            {{ trans_choice(':count mensagem vai no link|:count mensagens vão no link', $rows->count(), ['count' => $rows->count()]) }}
        </div>

        <div class="mt-2 flex max-h-72 flex-col gap-2.5 overflow-y-auto rounded-field border border-line bg-raised p-3">
            @foreach ($rows as $row)
                <div>
                    <div class="flex items-center gap-2 text-xs text-meta">
                        <span class="font-medium text-body">{{ $row->outbound() ? 'Você' : $customer->name }}</span>
                        <span class="font-mono">{{ $row->occurred_at?->format('d/m H:i') }}</span>
                    </div>
                    <p class="mt-0.5 whitespace-pre-line text-sm text-body">{{ $row->content }}</p>
                </div>
            @endforeach
        </div>

        {{-- The hash of each row's words as drawn above: issuing keeps only the
             rows that still match, so the link holds what was on this screen. --}}
        <form id="conversation-share-items-form" class="mt-3 flex flex-col gap-3">
            @csrf
            @foreach ($rows as $row)
                <input type="hidden" name="items[{{ $loop->index }}][id]" value="{{ $row->id }}">
                <input type="hidden" name="items[{{ $loop->index }}][hash]" value="{{ $fingerprint($row) }}">
            @endforeach

            <p class="rounded-field border border-hot-line bg-hot-soft px-3 py-2.5 text-sm text-hot-ink">
                Quem tiver este link poderá ler as mensagens selecionadas por {{ \App\Models\ConversationShare::TTL_HOURS }} horas.
                Você pode revogar o acesso antes disso.
            </p>

            <x-forms.button class="self-start"
                data-ak-ajax="conversation-share-items-form"
                data-ak-action="{{ route('customers.shares.store', $customer) }}">
                Gerar link
            </x-forms.button>
        </form>
    @endif
</div>
