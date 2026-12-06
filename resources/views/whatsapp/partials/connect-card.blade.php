{{-- Business: connecting a number that stays in the phone app.

     Slot: the same LGPD decision is editable in /organization, and the card lines
     up with the database again when the tab regains focus. Rendered only through
     <x-whatsapp.connect-card>, never through @include — the id comes from the
     component. --}}
<div id="{{ $slotId }}" class="mt-6 rounded-card border border-line bg-surface p-card" data-ak-wa-signup="{{ json_encode($signup) }}">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0">
            <div class="font-display text-lg font-semibold tracking-[-0.01em] text-ink">
                Conectar WhatsApp Business
            </div>
            <p class="mt-1 max-w-xl text-sm text-muted">
                Cadastro Incorporado da Meta. O número continua funcionando no app do celular — as
                conversas passam a ser espelhadas aqui.
            </p>

            {{-- The two surprises of a first connection, and both are decided
                 before the popup opens: the Facebook login, which reads as
                 "why do I need this to connect my own WhatsApp?", and the
                 portfolio, whose wrong choice only shows up much later, when
                 moving the number means disconnecting and starting over. --}}
            <p class="mt-2 max-w-xl text-sm text-meta">
                A Meta vai pedir login do Facebook — é assim que ela confirma quem autoriza a conexão.
                Use a conta que <span class="text-body">administra o portfólio empresarial da sua
                empresa</span>: é nele que o número fica registrado, e mudá-lo depois exige desconectar
                e refazer todo o processo.
            </p>
        </div>

        @if (filled($signup['configId']) && $handset && $lineState !== 'connected')
            {{-- Stays disabled until the history decision is on record: the
                 button is the gate, and what opens it is the server having
                 confirmed the choice. Not rendered at all without a paired
                 handset, nor once that handset's line is connected and
                 healthy — the JS enables this button on the decision's 200,
                 so a disabled one would not stay disabled. --}}
            <x-forms.button type="button" data-ak-wa-signup-start
                :disabled="! $organization?->hasDecidedAboutHistoryImport()">
                <x-heroicon-o-link class="size-icon" />
                {{ $lineState ? 'Reconectar' : 'Conectar' }}
            </x-forms.button>
        @endif
    </div>

    {{-- One person, one number, one line: what this screen connects is the
         administrator's own login handset, and Meta's popup cannot be told
         which number to accept — so the number is named before it opens, and
         any other is refused afterwards (ConnectWhatsappAccount). --}}
    @if (filled($signup['configId']))
        @if ($handset && $lineState === 'connected')
            <p class="mt-3 flex max-w-xl items-start gap-2 text-sm text-body">
                <x-heroicon-o-check-circle class="size-icon mt-0.5 shrink-0 text-good" />
                <span>
                    O seu número, <span class="font-medium text-ink">{{ \App\Support\WhatsApp\PhoneNumber::display($handset) }}</span>,
                    já está conectado — as conversas com clientes chegam aqui. Para conectar o número de
                    alguém da equipe, use o link de conexão dessa pessoa, em Equipe.
                </span>
            </p>
        @elseif ($handset && $lineState)
            <p class="mt-3 max-w-xl text-sm text-body">
                @if ($lineState === 'token_expired')
                    A conexão do seu número, <span class="font-medium text-ink">{{ \App\Support\WhatsApp\PhoneNumber::display($handset) }}</span>,
                    expirou. Reconecte o mesmo número para voltar a enviar mensagens — nenhuma conversa é perdida.
                @else
                    O seu número, <span class="font-medium text-ink">{{ \App\Support\WhatsApp\PhoneNumber::display($handset) }}</span>,
                    está sem sinal há mais de {{ \App\Services\DashboardOverviewService::SILENT_AFTER_DAYS }} dias.
                    Abra o WhatsApp Business nesse celular; se a conexão já tiver caído, reconecte o mesmo
                    número aqui — nenhuma conversa é perdida.
                @endif
            </p>
        @elseif ($handset)
            <p class="mt-3 max-w-xl text-sm text-body">
                Conecte o número <span class="font-medium text-ink">{{ \App\Support\WhatsApp\PhoneNumber::display($handset) }}</span>
                — o mesmo com que você entra no AKOP Pro. Outro número é recusado. Para conectar o número
                de alguém da equipe, use o link de conexão dessa pessoa, em Equipe.
            </p>
        @else
            <div class="mt-3 rounded-field border border-line bg-raised px-4 py-3 text-sm text-muted">
                Antes, cadastre e confirme o seu telefone na Visão geral. A linha conectada
                aqui tem que ser esse mesmo número.
            </div>
        @endif
    @endif

    @unless (filled($signup['configId']))
        <div class="mt-3 rounded-field border border-hot-soft bg-hot-soft px-4 py-3 text-sm text-hot">
            Defina <code class="font-mono text-xs">WHATSAPP_SIGNUP_CONFIG_ID</code> no
            <code class="font-mono text-xs">.env</code> — o id da configuração de Cadastro Incorporado,
            em <span class="text-body">WhatsApp → Configuração</span>. Ela precisa ter o Coexistence
            habilitado: no popup, a seleção de WABA dá lugar à opção de conectar uma conta existente.
        </div>
    @endunless

    {{-- The LGPD decision lives on the connect screen itself, not behind a
         click: the import window is 24h from the onboarding and does not reopen,
         so there is no asking later. --}}
    @if (filled($signup['configId']))
        <div class="mt-4 border-t border-line pt-4">
            <div class="text-sm font-medium text-ink">Antes de conectar: importar as conversas que já existem no celular?</div>
            <p class="mt-1 max-w-xl text-sm text-muted">
                Um número que já era usado no app do WhatsApp Business tem conversas anteriores. A Meta
                permite trazê-las para cá — são dados de pessoas que nunca falaram com o AKOP Pro, e a
                responsabilidade por eles é da sua organização.
            </p>

            <div class="mt-3 grid gap-2 sm:grid-cols-2" data-ak-wa-history-choices>
                <label class="flex cursor-pointer gap-3 rounded-field border border-line bg-canvas p-3 transition-colors has-[:checked]:border-accent has-[:checked]:bg-accent-soft">
                    <input type="radio" name="import_whatsapp_history" value="0" class="mt-0.5 accent-accent"
                        @checked($organization?->hasDecidedAboutHistoryImport() && ! $organization->import_whatsapp_history)>
                    <span>
                        <span class="block text-sm font-medium text-ink">Não importar</span>
                        <span class="mt-0.5 block text-sm text-muted">A timeline começa agora. Só entra o que chegar daqui em diante.</span>
                    </span>
                </label>

                <label class="flex cursor-pointer gap-3 rounded-field border border-line bg-canvas p-3 transition-colors has-[:checked]:border-accent has-[:checked]:bg-accent-soft">
                    <input type="radio" name="import_whatsapp_history" value="1" class="mt-0.5 accent-accent"
                        @checked($organization?->import_whatsapp_history)>
                    <span>
                        <span class="block text-sm font-medium text-ink">Importar o histórico</span>
                        <span class="mt-0.5 block text-sm text-muted">Traz as conversas anteriores do aparelho, com a responsabilidade de LGPD sobre esse dado retroativo.</span>
                    </span>
                </label>
            </div>

            <div class="mt-3 text-sm text-meta">
                @if ($organization?->hasDecidedAboutHistoryImport())
                    Decisão registrada por
                    {{ $organization->historyImportDecidedBy?->name ?? 'um administrador' }}
                    em {{ $organization->import_whatsapp_history_decided_at->format('d/m/Y \à\s H:i') }}.
                    Vale para as conexões a partir de agora e pode ser revista em Organização.
                @else
                    <span class="text-hot">Escolha uma das opções para liberar o botão Conectar.</span>
                    A janela da Meta é de 24 horas a partir da conexão e não reabre — depois não dá para
                    voltar atrás em nenhuma das duas direções.
                @endif
            </div>
        </div>
    @endif
</div>
