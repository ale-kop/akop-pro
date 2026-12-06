{{-- The organization's permanent join link.

     Slot: rotating or revoking returns this block rendered by the server, so
     the code on screen is always the one the database considers live. Rendered
     only through <x-organization.join-link>, never through @include — the id
     comes from the component. --}}
<div id="{{ $slotId }}" class="mt-3 rounded-card border border-line bg-surface p-card">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0">
            <div class="font-display text-sm font-bold text-ink">Link da equipe</div>
            <p class="mt-1 max-w-xl text-sm text-muted">
                É assim que alguém entra na equipe: um link só, que você compartilha. Quem abrir entra
                pelo WhatsApp do próprio celular, diz o nome e passa a entrar no AKOP Pro por esse
                número — como vendedor; se for o caso, você promove depois. Ninguém escolhe senha
                por ninguém.
            </p>
        </div>
    </div>

    {{-- Its own form, like the organization avatar above: `data-ak-ajax` reads
         the FormData of the form whose id it names, so a button with no form
         has nothing to post and no CSRF token to post it with. --}}
    <form id="join-link-issue-form">
        @csrf
    </form>

    @if (! $invite)
        <p class="mt-3 text-sm text-meta">
            Nenhum link ativo. Enquanto não existir um, ninguém novo entra na equipe.
        </p>

        <div class="mt-4">
            <x-forms.button type="button" data-ak-ajax="join-link-issue-form"
                data-ak-action="{{ $issueRoute }}">
                <x-heroicon-o-link class="size-icon" /> Gerar link
            </x-forms.button>
        </div>
    @else
        <div class="mt-4 flex flex-col gap-2 rounded-field border border-line bg-canvas p-3">
            <div class="font-mono text-sm break-all text-ink">{{ $invite->joinUrl() }}</div>

            <div class="flex flex-wrap items-center gap-3 text-sm">
                <x-forms.button type="button" variant="link"
                    data-ak-copy-text="{{ $invite->joinUrl() }}">Copiar link</x-forms.button>

                @if ($invite->whatsappUrl())
                    <x-forms.button type="button" variant="link"
                        data-ak-copy-text="{{ $invite->whatsappUrl() }}">Copiar link do WhatsApp</x-forms.button>
                @endif
            </div>
        </div>

        <p class="mt-3 text-sm text-meta">
            @if ($invite->join_count > 0)
                {{ trans_choice(':count pessoa entrou|:count pessoas entraram', $invite->join_count, ['count' => $invite->join_count]) }}
                por este link, a última em {{ $invite->last_joined_at?->format('d/m/Y \à\s H:i') }}.
            @else
                Ninguém entrou por este link ainda.
            @endif
            Criado por {{ $invite->createdBy?->name ?? 'um administrador removido' }}.
        </p>

        {{-- Both actions are offered because they answer different situations:
             rotating is for a link that has been over-shared, revoking is for
             "nobody should be joining right now". --}}
        <form id="join-link-revoke-form">
            @csrf
            @method('DELETE')
        </form>

        <div class="mt-4 flex flex-wrap gap-3">
            <x-forms.button type="button" data-ak-ajax="join-link-issue-form"
                data-ak-action="{{ $issueRoute }}">
                Gerar link novo
            </x-forms.button>

            <x-forms.button type="button" variant="ghost" data-ak-ajax="join-link-revoke-form"
                data-ak-action="{{ $revokeRoute }}">
                Desativar
            </x-forms.button>
        </div>

        <p class="mt-2 text-xs text-meta">
            Gerar um link novo desliga o atual na hora — quem tiver o antigo salvo precisa do novo.
        </p>
    @endif
</div>
