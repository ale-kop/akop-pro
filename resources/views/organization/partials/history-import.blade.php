{{-- Rendered only through <x-organization.history-import>, never @include —
     the id comes from the component. --}}
<div id="{{ $slotId }}" class="mt-6 border-t border-line pt-4">
    <div class="font-display text-sm font-bold text-ink">Histórico do celular</div>

    <p class="mt-1 text-sm text-muted">
        @if (! $decided)
            Enquanto ninguém decide, quem conecta o WhatsApp escolhe na hora, conversa por conversa, o que
            fica de fora — e as outras entram com o histórico do celular.
        @elseif ($organization->import_whatsapp_history)
            Ao conectar um número, as conversas que já estavam no celular entram no AKOP Pro. Quem conecta
            ainda escolhe, conversa por conversa, as pessoais que ficam de fora.
        @else
            Ao conectar um número, a linha do tempo começa do zero: as conversas que já existiam
            no aparelho não são importadas. Quem conecta ainda escolhe as conversas pessoais que ficam de fora.
        @endif
    </p>

    @if ($canEdit)
        {{-- Deciding or revising it, with a Salvar of its own: this screen is
             not on the way to a connection, so a choice that saved on a click
             would be a decision made by brushing past it. The radios start
             unchecked until a decision exists, and the request requires one,
             so an empty Salvar records nothing. --}}
        <form id="history-import-form" class="mt-3 flex flex-col gap-3">
            @csrf
            @method('PATCH')

            <x-whatsapp.history-choices :organization="$organization" />

            <div>
                <x-forms.button data-ak-ajax="history-import-form"
                    data-ak-action="{{ route('organization.history-import.update') }}">
                    Salvar decisão
                </x-forms.button>
            </div>
        </form>
    @endif

    <p class="mt-2 text-sm text-meta">
        @if ($decided)
            Decidido por {{ $organization->historyImportDecidedBy?->name ?? 'um administrador removido' }}
            em {{ $organization->import_whatsapp_history_decided_at->format('d/m/Y \à\s H:i') }}.
            Vale para as conexões a partir de agora.
        @else
            Ainda não decidido.
        @endif

        @unless ($canEdit)
            Só um administrador pode alterar esta decisão.
        @endunless
    </p>
</div>
