{{-- data-status stays "processing" forever on purpose: unlike poll-slot.js's
     other uses (a job that reaches a final state), this log has no
     "finished" — it keeps tailing new messages for as long as the element is
     on the page, which is exactly what watching a live test needs.

     `data-poll-endless` is what says so to the module. Everything else it polls
     is bounded, because a slot still `pending` after twenty minutes usually
     means the queue worker died and nothing will ever write a final state — but
     that reasoning does not apply to a log with no final state to write. --}}
<div id="{{ $slotId }}" class="rounded-card border border-line bg-surface p-card"
    data-ak-poll-slot data-status="processing" data-poll-endless
    data-poll-url="{{ route('whatsapp.demo.messages.log') }}">
    <div>
        <div class="font-display text-lg font-semibold tracking-[-0.01em] text-ink">Mensagens capturadas</div>
        <p class="mt-1 text-sm text-muted">
            Toda mensagem recebida ou espelhada do celular pela conexão Business aparece aqui, de todos os
            números conectados. Atualiza sozinho a cada poucos segundos.
        </p>
    </div>

    @if ($interactions->isEmpty())
        <div class="mt-4 rounded-field border border-dashed border-line-2 px-4 py-6 text-center text-sm text-faint">
            Nenhuma mensagem capturada ainda. Conecte um número acima e mande uma mensagem pelo WhatsApp do celular.
        </div>
    @else
        <div class="mt-4 flex flex-col gap-3">
            @foreach ($interactions as $interaction)
                @php ($outbound = $interaction->outbound())

                <div class="rounded-field border border-line-2 bg-raised px-4 py-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <span @class([
                            'inline-flex items-center gap-1.5 rounded-field px-2 py-0.5 font-mono text-xs font-bold uppercase tracking-[0.08em]',
                            'bg-accent-soft text-accent' => $outbound,
                            'bg-good-soft text-good' => ! $outbound,
                        ])>
                            {{ $outbound ? 'Enviada' : 'Recebida' }}
                        </span>
                        <span class="text-sm font-semibold text-ink">{{ $interaction->customer?->name ?? 'Contato desconhecido' }}</span>
                        @if ($interaction->customer?->whatsapp_number)
                            <span class="font-mono text-xs text-meta">+{{ $interaction->customer->whatsapp_number }}</span>
                        @endif
                        <span class="font-mono text-xs text-meta">{{ $interaction->occurred_at?->format('d/m H:i:s') }}</span>
                    </div>

                    {{-- Superadmin-only, but during a support visit the tenant is the
                         visited organization, and this log would read its messages
                         out. The role is no exception to whose words these are. --}}
                    @if ($interaction->textVisibleTo(auth()->user()))
                        <p class="mt-2 whitespace-pre-line text-sm text-body">{{ $interaction->content }}</p>
                    @else
                        <x-customers.private-text class="mt-2" />
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</div>
