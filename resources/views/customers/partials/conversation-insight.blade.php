@php
    $content = $read?->content ?? [];
    $working = in_array($status, ['pending', 'processing']);
@endphp

{{--
    "Quem é o cliente" — the one section about the person, drawn by the
    conversation read (docs-and-specs/customer-ficha-phase-2.md). The summary
    on record stays on screen while a newer read is on its way or after one
    failed; only a customer with no summary yet gets the spinner or the
    failure in its place (see the component's docblock).

    No "o que quer", no "fatos", no history of deals: what the customer pushed
    back on, who decides and the deadline are "Destaques", quote-checked, and
    "Negócios" lists the won and lost deals live. The tone and the topics stay
    visible because they are what the prompts read — the section says what
    the AI read.
--}}
<div id="{{ $slotId }}" class="scroll-mt-1" data-ak-poll-slot data-status="{{ $status }}" data-poll-url="{{ route('customers.conversation-insight.show', $customer) }}">
    <div class="flex items-center justify-between gap-3">
        <div>
            <x-section-title>Quem é o cliente</x-section-title>
            @if ($read)
                <div class="mt-0.5 text-xs text-faint">
                    @if ($coveredUntilLabel)
                        Baseado nas conversas até {{ $coveredUntilLabel }} ·
                    @endif
                    Atualizado {{ $read->updated_at->diffForHumans() }}
                </div>
            @endif
        </div>

        {{-- The seller's lever against a wrong paragraph: the rolling read
             contradicts its previous summary only for a note that corrects it,
             so a misreading nobody noted is carried until a read inherits
             nothing — this, or the weekly rebuild. Offered once there is
             something to redo — a summary, or a first read that failed. --}}
        @if ($read || $status === 'failed')
            <form id="customer-{{ $customer->id }}-reread-form" class="contents">
                @csrf
            </form>
            <x-forms.button
                variant="link"
                class="shrink-0 text-xs! font-normal! text-muted! no-underline! hover:text-ink!"
                :disabled="$working"
                data-ak-ajax="customer-{{ $customer->id }}-reread-form"
                data-ak-action="{{ route('customers.conversation-insight.store', $customer) }}">
                Reler do zero
            </x-forms.button>
        @endif
    </div>

    @if (! $read && $working)
        <div class="mt-4 flex items-center gap-2 text-sm text-muted">
            <x-heroicon-o-arrow-path class="size-icon-xs shrink-0 animate-spin" />
            Lendo o histórico de conversas…
        </div>
    @elseif (! $read && $status === 'failed')
        <div class="mt-3 flex items-center gap-3 rounded-field border border-bad-line bg-bad-soft px-4 py-3">
            <x-heroicon-o-exclamation-triangle class="size-icon shrink-0 text-bad" />
            <p class="text-sm text-body">Não foi possível analisar o histórico. Uma nova tentativa acontece sozinha na próxima conversa registrada, ou agora, em "Reler do zero".</p>
        </div>
    @elseif (! $read)
        <div class="mt-3 flex items-center gap-3 rounded-field border border-accent-line bg-accent-soft px-4 py-3">
            <x-heroicon-o-chat-bubble-bottom-center-text class="size-icon shrink-0 text-accent" />
            <p class="text-sm text-body">Ainda não há histórico suficiente. Quem é essa pessoa e o que já foi conversado aparecem sozinhos assim que houver conversas registradas com este cliente.</p>
        </div>
    @else
        @if ($working)
            <div class="mt-2 flex items-center gap-1.5 text-xs text-muted">
                <x-heroicon-o-arrow-path class="size-icon-xs shrink-0 animate-spin" />
                Atualizando com as conversas novas…
            </div>
        @elseif ($status === 'failed')
            <div class="mt-2 flex items-center gap-1.5 text-xs text-bad-ink">
                <x-heroicon-o-exclamation-triangle class="size-icon-xs shrink-0" />
                A última atualização falhou. Uma nova tentativa acontece sozinha na próxima conversa registrada.
            </div>
        @endif

        @if (! empty($content['summary']))
            <p class="mt-3 text-base leading-relaxed text-ink">{{ $content['summary'] }}</p>
            {{-- The seller's correction: a note says what is right, and the
                 next read states it in place of the wrong sentence
                 (README.md, "One section about the customer"). --}}
            <p class="mt-1.5 text-xs text-faint">Algo errado no resumo? Registre a correção numa nota no histórico; a próxima leitura a aplica.</p>
        @endif

        @if (! empty($content['tone']))
            <p class="mt-2 text-sm text-muted">Como se comunica: <span class="text-body">{{ $content['tone'] }}</span></p>
        @endif

        @if (! empty($content['topics']))
            <div class="mt-6">
                <div class="text-sm font-semibold text-ink">Assuntos recorrentes</div>
                <ul class="mt-2 list-disc pl-5">
                    @foreach ($content['topics'] as $topic)
                        <li class="text-sm leading-relaxed text-body">{{ $topic }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    @endif
</div>
