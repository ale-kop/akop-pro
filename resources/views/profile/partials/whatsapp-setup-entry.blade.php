@php
    use App\Services\DashboardOverviewService;
    use App\Support\WhatsApp\PhoneNumber;
@endphp

{{-- Where the WhatsApp setup stands, on the home. Rendered only through
     <x-profile.whatsapp-setup-entry>, never @include — the id comes from the
     component. The steps themselves open in #focus-modal; this card only says
     how far along they are and what comes next. --}}
<div id="{{ $slotId }}">
    @if ($available)
        @if ($phoneDone && $lineDone)
            {{-- Both done: one line of status. It stays, because it is where a
                 dropped connection comes back to ask for attention. --}}
            <div class="mt-6 grid grid-cols-[56px_minmax(0,1fr)] items-center gap-x-4 gap-y-1 rounded-card border border-good-line bg-surface py-2.5 pr-4 pl-2.5 sm:grid-cols-[76px_minmax(0,1fr)_auto]">
                <div class="rounded-field bg-good-soft p-0.5">
                    <x-illustrations.all-set />
                </div>

                <div class="min-w-0">
                    <div class="text-sm font-semibold text-ink">Seu WhatsApp está no AKOP Pro</div>
                    <div class="mt-0.5 flex flex-wrap gap-x-3.5 gap-y-1 text-xs text-body">
                        <span class="inline-flex items-center gap-1">
                            <x-heroicon-s-check-circle class="size-icon text-good" /> Telefone confirmado
                        </span>
                        <span class="inline-flex items-center gap-1">
                            <x-heroicon-s-check-circle class="size-icon text-good" /> {{ $linkedConnected ? 'Conectado como aparelho' : 'Conectado ao AKOP Pro' }}
                        </span>
                        <span class="text-muted">{{ PhoneNumber::display($user->whatsapp_number) }}</span>
                    </div>
                </div>

                <x-forms.button type="button" variant="ghost" class="col-start-2 justify-self-start text-xs! sm:col-start-auto"
                    data-ak-modal-open="main-modal" data-ak-modal-url="{{ route('profile.edit', $user) }}">
                    Gerenciar
                </x-forms.button>
            </div>

            @if ($linkedTriage)
                {{-- The one thing left after pairing by the direct connection: which chats stay
                     out. Said with its deadline, because past it the history is
                     dropped and every chat enters as it arrives — silence must not
                     read as consent. --}}
                <div class="mt-3 flex flex-wrap items-center gap-3 rounded-field border border-accent-line bg-accent-soft px-4 py-3">
                    {{-- Icon and sentence are one item with a basis, so on a
                         phone the button wraps below instead of squeezing the
                         sentence, and the icon never wraps away on its own. --}}
                    <div class="flex min-w-0 flex-[1_1_15rem] items-start gap-3">
                        <x-heroicon-o-chat-bubble-left-right class="mt-0.5 size-icon shrink-0 text-accent" />
                        <div class="min-w-0 flex-1 text-sm text-accent-ink">
                            <span class="font-semibold">Escolha as conversas que ficam de fora.</span>
                            @if ($linked->imports_history)
                                O histórico de 90 dias espera por você
                                @if ($linked->triage_expires_at)
                                    até {{ $linked->triage_expires_at->format('d/m \à\s H:i') }}
                                @endif
                                — depois disso, ele não entra, e as mensagens recebidas desde a conexão entram sozinhas.
                            @else
                                Sua empresa decidiu não importar as conversas antigas: as que ficarem entram a partir da conexão.
                                @if ($linked->triage_expires_at)
                                    Escolha até {{ $linked->triage_expires_at->format('d/m \à\s H:i') }} — depois disso, todas entram, inclusive as pessoais.
                                @endif
                            @endif
                        </div>
                    </div>
                    <x-forms.button type="button" data-ak-modal-open="main-modal"
                        data-ak-modal-url="{{ route('profile.linked-device.triage', $user) }}">
                        Escolher
                    </x-forms.button>
                </div>
            @endif
        @else
            @php
                // What the card names as next. The flow behind it decides the
                // same thing from the same facts (`screen`), so the two never
                // disagree about where the person is.
                [$next, $detail] = match ($screen) {
                    'phone' => ['Cadastre e confirme seu telefone', $needsFixing
                        ? 'A conexão do seu WhatsApp caiu e espera por esta etapa: a reconexão usa esse mesmo número.'
                        : 'Uma mensagem do seu celular confirma o número. Leva menos de um minuto.'],
                    'reconnect' => $lineState === 'token_expired'
                        ? ['A conexão com o AKOP Pro expirou', 'Reconecte o mesmo número para voltar a enviar mensagens. Nenhuma conversa é perdida.']
                        : ['Seu WhatsApp está sem sinal', 'Nada chega do seu número há mais de '.DashboardOverviewService::SILENT_AFTER_DAYS.' dias. Nenhuma conversa é perdida.'],
                    'linked-pairing' => ['Conecte seu WhatsApp', 'O pareamento está aberto, esperando o seu celular.'],
                    'linked-stopped' => ['O AKOP Pro parou de ler o seu WhatsApp', 'As conversas deste WhatsApp não estão entrando no AKOP Pro agora.'],
                    'linked-held' => ['A leitura do seu WhatsApp está pausada', 'O AKOP Pro pausou a leitura de todos os WhatsApps conectados. Ela volta assim que liberarmos, sem você fazer nada.'],
                    'unavailable' => ['A conexão do WhatsApp está pausada', 'Por enquanto não dá para conectar um WhatsApp novo. Avisamos por aqui quando voltar.'],
                    default => ['Conecte suas conversas ao AKOP Pro', 'O último passo: as conversas com clientes passam a entrar sozinhas.'],
                };
                $paused = in_array($screen, ['linked-held', 'unavailable'], true);
                $alert = $needsFixing || $paused;
            @endphp

            {{-- One tinted line, the idiom of every "you should act" banner —
                 not a card of its own: the only card on the home is the
                 question in "Para decidir hoje". The illustration and the
                 badge the card used to carry live on in the flow itself. --}}
            <div @class([
                'mt-5 flex flex-wrap items-center gap-x-4 gap-y-2 rounded-field border px-4 py-3',
                'border-hot-line bg-hot-soft' => $alert,
                'border-accent-line bg-accent-soft' => ! $alert,
            ])>
                @if ($alert)
                    <x-heroicon-o-exclamation-triangle class="size-icon shrink-0 text-hot" />
                @else
                    <x-heroicon-o-chat-bubble-left-right class="size-icon shrink-0 text-accent" />
                @endif

                <div @class(['min-w-0 flex-1 text-sm', 'text-hot-ink' => $alert, 'text-accent-ink' => ! $alert])>
                    {{-- The step's name as the flow writes it, then why. --}}
                    <span class="font-semibold">{{ $next }}.</span>
                    {{ $detail }}
                </div>

                <div @class(['flex shrink-0 items-center gap-2 text-xs', 'text-hot-ink' => $alert, 'text-accent-ink' => ! $alert])>
                    <span class="flex gap-0.5">
                        @foreach (range(1, 2) as $bar)
                            <span @class(['h-1 w-5 rounded-full', 'bg-good' => $bar <= $doneCount, 'bg-white/80' => $bar > $doneCount])></span>
                        @endforeach
                    </span>
                    {{ $doneCount }} de 2
                </div>

                {{-- `data-ak-modal-autoopen` only on the first visit, and only here —
                     this button exists only while something is left to do, so a
                     setup already finished never opens by itself. A pause has
                     nothing in the flow to do, so it has no button at all. --}}
                @unless ($paused)
                    <x-forms.button type="button" variant="link" :class="$alert ? 'shrink-0 text-hot-ink! hover:text-ink!' : 'shrink-0 text-accent-ink! hover:text-ink!'"
                        data-ak-modal-open="focus-modal" data-ak-modal-url="{{ route('profile.whatsapp.setup', $user) }}"
                        :data-ak-modal-autoopen="$autoOpen">
                        {{ match (true) { $alert => 'Resolver', $doneCount === 0 && $screen === 'phone' && ! $awaitingCode => 'Começar', default => 'Continuar' } }}
                    </x-forms.button>
                @endunless
            </div>
        @endif
    @endif
</div>
