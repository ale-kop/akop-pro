@php
    use App\Actions\Assistant\PairSellerNumber;
    use App\Services\DashboardOverviewService;
@endphp

{{-- "Configure seu WhatsApp", the flow inside #focus-modal. Rendered only
     through <x-profile.whatsapp-setup>, never @include — the id comes from the
     component, which also decides the screen (`screen()` in its facts) and
     explains who reaches Meta how.

     Two columns, the way a checkout is laid out: on the left what the step is
     about — the handset itself, drawn, wherever the step happens on the
     phone, an illustration where it is a decision — and on the right the one
     thing to do. Under `md` the left column goes: the person is usually on
     the phone being drawn. --}}
{{-- `data-ak-step-key` names each part that can change state, and
     `step-progress.js` animates only the names that were not on screen the
     last time this flow was seen — the poll re-renders it every three seconds,
     and a motion replayed on every tick would be noise. --}}
<div id="{{ $slotId }}" @if ($available) data-ak-poll-slot data-status="{{ $status }}"
    data-poll-url="{{ route('profile.whatsapp.show', $user) }}"
    data-ak-step-progress="whatsapp-setup:{{ $user->id }}" @endif>
    @if (! $available)
        <x-dialog-header>Configure seu WhatsApp</x-dialog-header>
        <p class="p-6 text-sm text-muted">A configuração do WhatsApp não está disponível agora. Avise o suporte do AKOP Pro.</p>
    @else
        @php
            $tone = match ($screen) {
                'done' => 'bg-good-soft',
                'reconnect', 'linked-stopped', 'linked-held', 'unavailable' => 'bg-hot-soft',
                default => 'bg-accent-soft',
            };
            $eyebrowTone = match ($screen) {
                'done' => 'text-good-ink',
                'reconnect', 'linked-stopped', 'linked-held', 'unavailable' => 'text-hot-ink',
                default => 'text-accent',
            };
            $leadTone = match ($screen) {
                'done' => 'text-good-ink',
                'reconnect', 'linked-stopped', 'linked-held', 'unavailable' => 'text-hot-ink',
                default => 'text-accent-ink',
            };
        @endphp

        {{-- `group/signup` is what the Meta screen hangs its "janela aberta"
             state on: `whatsapp-signup.js` marks this root while Meta's popup
             is open, and both columns follow it. --}}
        <div @if ($signup) data-ak-wa-signup="{{ json_encode($signup) }}" @endif
            class="group/signup grid min-h-full md:min-h-[42rem] md:grid-cols-[minmax(0,25rem)_minmax(0,1fr)]">

            {{-- ─── Left · what this step is about ──────────────────────── --}}
            <aside class="{{ $tone }} flex flex-col items-center gap-6 p-8 max-md:hidden">
                <div class="flex flex-col gap-1.5 self-stretch">
                    @switch($screen)
                        @case('phone')
                            <div class="text-xs font-bold uppercase tracking-[0.04em] {{ $eyebrowTone }}">No seu celular</div>
                            <h3 class="font-display text-xl font-semibold leading-tight tracking-[-0.01em] text-ink">A mensagem já vai escrita</h3>
                            <p class="text-sm {{ $leadTone }}">É só tocar em enviar. O próprio envio confirma o número.</p>
                            @break
                        @case('linked-pairing')
                            <div class="text-xs font-bold uppercase tracking-[0.04em] {{ $eyebrowTone }}">No celular {{ $handset }}</div>
                            <h3 class="font-display text-xl font-semibold leading-tight tracking-[-0.01em] text-ink">Aparelhos conectados → Conectar aparelho</h3>
                            <p class="text-sm {{ $leadTone }} pointer-coarse:hidden">O celular abre a câmera. Aponte para o código ao lado — ou toque em "Conectar com número de telefone" e digite as 8 letras.</p>
                            <p class="hidden text-sm {{ $leadTone }} pointer-coarse:block">Toque em "Conectar com número de telefone" e cole as 8 letras.</p>
                            @break
                        @case('done')
                            <div class="text-xs font-bold uppercase tracking-[0.04em] {{ $eyebrowTone }}">No seu celular</div>
                            <h3 class="font-display text-xl font-semibold leading-tight tracking-[-0.01em] text-ink">É nessa conversa que chegam os avisos</h3>
                            <p class="text-sm {{ $leadTone }}">E é por ela que você pergunta sobre qualquer cliente, pelo nome.</p>
                            @break
                        @default
                            <div class="flex flex-col gap-1.5 group-data-[signup-open=true]/signup:hidden">
                                <div class="text-xs font-bold uppercase tracking-[0.04em] {{ $eyebrowTone }}">{{ $needsFixing ? 'Nenhuma conversa é perdida' : 'Último passo' }}</div>
                                <h3 class="font-display text-xl font-semibold leading-tight tracking-[-0.01em] text-ink">Suas conversas entram sozinhas</h3>
                                <p class="text-sm {{ $leadTone }}">O WhatsApp continua no seu celular, do jeito de sempre. Cada conversa com cliente aparece no histórico dele.</p>
                            </div>
                            @if ($screen === 'reconnect')
                                <div class="hidden flex-col gap-1.5 group-data-[signup-open=true]/signup:flex">
                                    <div class="text-xs font-bold uppercase tracking-[0.04em] {{ $eyebrowTone }}">Pela Meta</div>
                                    <h3 class="font-display text-xl font-semibold leading-tight tracking-[-0.01em] text-ink">Você autoriza lá, a gente cuida do resto</h3>
                                    <p class="text-sm {{ $leadTone }}">A conexão é feita na janela oficial da Meta. O AKOP Pro nunca vê a sua senha do Facebook.</p>
                                </div>
                            @endif
                    @endswitch
                </div>

                <div class="mt-auto flex justify-center">
                    @switch($screen)
                        @case('phone')
                            <x-whatsapp.phone>
                                <span class="max-w-48 self-center rounded-md bg-[#fdf6dc] px-2.5 py-1.5 text-center text-[10px] text-[#6b5a17]">
                                    Esta conversa confirma o seu número no AKOP Pro.
                                </span>

                                <x-slot:composer>
                                    <span class="flex min-h-9 flex-1 items-center rounded-full bg-surface px-3 font-mono text-xs font-bold text-ink">
                                        {{ $pairingMessage ?? PairSellerNumber::KEYWORD.' ····' }}
                                    </span>
                                    <span class="relative grid size-9 shrink-0 place-items-center rounded-full bg-good text-surface">
                                        @if ($awaitingCode)
                                            <span class="absolute inset-0 animate-ping rounded-full bg-good/40 motion-reduce:animate-none"></span>
                                        @endif
                                        <x-heroicon-s-paper-airplane class="relative size-icon" />
                                    </span>
                                </x-slot:composer>
                            </x-whatsapp.phone>
                            @break
                        @case('linked-pairing')
                            <x-whatsapp.phone :chat="false">
                                <div class="flex h-full flex-col bg-ink">
                                    <div class="flex items-center gap-2 px-3.5 pt-6 pb-2.5 text-xs font-semibold text-surface">
                                        <x-heroicon-o-chevron-left class="size-icon-xs" />
                                        Conectar aparelho
                                    </div>
                                    <div class="flex flex-1 flex-col items-center justify-center gap-5">
                                        <div class="relative size-40 overflow-hidden">
                                            <span class="absolute top-0 left-0 size-7 rounded-tl-xl border-t-3 border-l-3 border-[#7fd1ad]"></span>
                                            <span class="absolute top-0 right-0 size-7 rounded-tr-xl border-t-3 border-r-3 border-[#7fd1ad]"></span>
                                            <span class="absolute bottom-0 left-0 size-7 rounded-bl-xl border-b-3 border-l-3 border-[#7fd1ad]"></span>
                                            <span class="absolute right-0 bottom-0 size-7 rounded-br-xl border-r-3 border-b-3 border-[#7fd1ad]"></span>
                                            <x-heroicon-o-qr-code class="absolute inset-6 text-surface/30" />
                                            <span class="absolute inset-x-3.5 top-4 h-0.5 rounded-full bg-[#7fd1ad] shadow-[0_0_12px_#7fd1ad] motion-safe:animate-scan"></span>
                                        </div>
                                        <span class="px-5 text-center text-xs text-line-2">Aponte para o QR Code na tela do computador</span>
                                    </div>
                                </div>
                            </x-whatsapp.phone>
                            @break
                        @case('done')
                            <x-whatsapp.phone>
                                <span class="self-end rounded-xl rounded-br-sm bg-[#d9fdd3] px-2.5 py-1.5 font-mono font-bold text-ink">{{ PairSellerNumber::KEYWORD }}</span>
                                <span class="max-w-48 self-start rounded-xl rounded-bl-sm bg-surface px-2.5 py-1.5 text-ink">
                                    WhatsApp conectado, {{ explode(' ', $user->name)[0] }}! A partir de agora eu te aviso quando um cliente esfriar{{ $user->receivesDeliveryNotices() ? ' ou uma mensagem sua não for entregue' : '' }}.
                                </span>

                                <x-slot:composer>
                                    <span class="flex min-h-9 flex-1 items-center rounded-full bg-surface px-3 text-xs text-faint">Mensagem</span>
                                    <span class="size-9 shrink-0 rounded-full bg-good"></span>
                                </x-slot:composer>
                            </x-whatsapp.phone>
                            @break
                        @default
                            <img src="{{ asset('img/onboarding-conexao.webp') }}" alt="" width="380" height="380"
                                class="aspect-square w-full max-w-[23.75rem] group-data-[signup-open=true]/signup:hidden" />
                            @if ($screen === 'reconnect')
                                <img src="{{ asset('img/onboarding-meta.webp') }}" alt="" width="380" height="380"
                                    class="hidden aspect-square w-full max-w-[23.75rem] group-data-[signup-open=true]/signup:block" />
                            @endif
                    @endswitch
                </div>
            </aside>

            {{-- ─── Right · the one thing to do ─────────────────────────── --}}
            <section class="flex min-w-0 flex-col gap-6 p-6 md:p-9">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <ol aria-label="Etapas" class="flex flex-wrap items-center gap-2 text-xs font-semibold">
                        @foreach ($steps as $step)
                            @unless ($loop->first)
                                <li aria-hidden="true" @class([
                                    'h-0.5 w-5 rounded-full',
                                    'bg-good' => $steps[$loop->index - 1]['state'] === 'done',
                                    'bg-line-2' => $steps[$loop->index - 1]['state'] !== 'done',
                                ])></li>
                            @endunless
                            <li @if (in_array($step['state'], ['current', 'waiting', 'alert'], true)) aria-current="step" @endif @class([
                                'flex items-center gap-1.5',
                                'text-good-ink' => $step['state'] === 'done',
                                'text-ink' => $step['state'] === 'current',
                                'text-hot-ink' => in_array($step['state'], ['waiting', 'alert'], true),
                                'text-meta' => $step['state'] === 'todo',
                            ])>
                                @switch($step['state'])
                                    @case('done')
                                        <span class="grid size-5 place-items-center rounded-full bg-good text-surface"><x-heroicon-s-check class="size-3" /></span>
                                        @break
                                    @case('waiting')
                                        <span class="grid size-5 place-items-center rounded-full border-[1.5px] border-hot bg-hot-soft text-hot"><x-heroicon-o-clock class="size-3" /></span>
                                        @break
                                    @case('alert')
                                        <span class="grid size-5 place-items-center rounded-full border-[1.5px] border-hot bg-hot-soft text-hot"><x-heroicon-s-exclamation-triangle class="size-3" /></span>
                                        @break
                                    @case('current')
                                        <span class="grid size-5 place-items-center rounded-full bg-accent font-mono text-[10px] text-surface">{{ $loop->iteration }}</span>
                                        @break
                                    @default
                                        <span class="grid size-5 place-items-center rounded-full border-[1.5px] border-line-2 font-mono text-[10px]">{{ $loop->iteration }}</span>
                                @endswitch
                                {{ $step['label'] }}
                            </li>
                        @endforeach
                    </ol>

                    <div class="flex items-center gap-1">
                        @unless ($screen === 'done')
                            <x-forms.button type="button" variant="link" class="px-3 text-muted! no-underline!" data-close>Continuar depois</x-forms.button>
                        @endunless
                        <x-forms.button type="button" variant="icon" data-close aria-label="Fechar">
                            <x-heroicon-o-x-mark />
                        </x-forms.button>
                    </div>
                </div>

                <div data-ak-step-key="screen:{{ $screen }}"
                    class="flex min-h-0 flex-1 flex-col gap-6 motion-safe:data-[entered=true]:animate-step-rise">
                    @switch($screen)
                        {{-- ─── Telefone ─────────────────────────────────── --}}
                        @case('phone')
                            <div class="flex flex-col gap-2">
                                <h2 class="font-display text-2xl font-semibold leading-tight tracking-[-0.02em] text-ink">Cadastre e confirme seu telefone</h2>
                                <p class="text-body">
                                    Mande uma mensagem do seu celular para o WhatsApp do AKOP Pro: o próprio envio confirma o
                                    número. É com ele que você entra no site, recebe avisos sobre os seus clientes e pergunta
                                    sobre eles por lá.
                                </p>
                                @if ($needsFixing)
                                    <p class="text-sm text-hot-ink">A conexão do seu WhatsApp espera por esta etapa: a reconexão usa esse mesmo número.</p>
                                @endif
                            </div>

                            @if ($awaitingCode)
                                {{-- On a computer the QR Code leads, because the
                                     handset is the other device in the room; on a
                                     phone the link opens WhatsApp right there. The
                                     pointer, not the width, is what says which —
                                     a narrow window on a laptop still has a camera
                                     to point at it. --}}
                                <div data-ak-step-key="phone:code:{{ $user->whatsapp_pairing_code }}"
                                    class="flex flex-col gap-4 motion-safe:data-[entered=true]:animate-step-settle">
                                    <div class="flex flex-wrap items-center gap-5 rounded-card border border-line bg-surface p-5 pointer-coarse:hidden">
                                        @if ($pairingUrlQr)
                                            <img src="{{ $pairingUrlQr }}" alt="QR Code que abre a conversa com o AKOP Pro no celular"
                                                width="160" height="160" class="size-40 shrink-0 rounded-field border border-line bg-white" />
                                        @endif
                                        <div class="flex min-w-48 flex-1 flex-col gap-2.5">
                                            <div class="font-semibold text-ink">Aponte a câmera do celular</div>
                                            <p class="text-sm text-muted">O WhatsApp abre no celular com a mensagem pronta para o AKOP Pro. É só enviar.</p>
                                            {{-- A new tab: this flow is polling for the
                                                 pairing, and leaving it would lose the
                                                 moment it turns. --}}
                                            <x-forms.button variant="ghost" class="self-start" target="_blank" rel="noopener noreferrer" href="{{ $pairingUrl }}">
                                                Abrir o WhatsApp neste computador
                                            </x-forms.button>
                                        </div>
                                    </div>

                                    <div class="hidden flex-col gap-2 pointer-coarse:flex">
                                        <x-forms.button class="h-13 w-full text-base" target="_blank" rel="noopener noreferrer" href="{{ $pairingUrl }}">
                                            Abrir o WhatsApp
                                        </x-forms.button>
                                        <p class="text-center text-sm text-muted">A conversa com o AKOP Pro abre com a mensagem escrita. Envie e volte para cá.</p>
                                    </div>

                                    <div class="flex flex-wrap items-center gap-2.5 text-sm text-muted">
                                        <span>Prefere digitar? Mande</span>
                                        <span class="inline-flex items-center gap-2 rounded-field border border-accent-line bg-accent-soft py-1 pr-1 pl-3">
                                            <span class="font-mono font-bold tracking-[0.04em] text-ink">{{ $pairingMessage }}</span>
                                            <x-forms.button type="button" variant="link" class="rounded-md bg-surface px-2 py-1 text-xs no-underline!"
                                                data-ak-copy-text="{{ $pairingMessage }}">Copiar</x-forms.button>
                                        </span>
                                        <span>para <span class="font-semibold text-ink">{{ $assistantNumberLabel }}</span></span>
                                    </div>
                                </div>

                                <div role="status" class="mt-auto flex flex-wrap items-center justify-between gap-3 rounded-card border border-dashed border-accent-line px-4 py-3.5">
                                    <div class="flex items-center gap-3.5">
                                        <span class="size-2.5 shrink-0 animate-pulse rounded-full bg-accent motion-reduce:animate-none"></span>
                                        <div>
                                            <div class="text-sm font-semibold text-ink">Esperando a sua mensagem…</div>
                                            <div class="text-xs text-muted">
                                                Esta tela avança sozinha quando ela chegar. O código vale por
                                                {{ PairSellerNumber::CODE_TTL_MINUTES }} minutos.
                                            </div>
                                        </div>
                                    </div>

                                    <form id="whatsapp-pairing-form" class="contents">
                                        @csrf

                                        <x-forms.button variant="link" class="text-xs" data-ak-ajax="whatsapp-pairing-form"
                                            data-ak-action="{{ route('profile.whatsapp.pairing.store', $user) }}">
                                            Gerar outro código
                                        </x-forms.button>
                                    </form>
                                </div>

                                <p class="text-xs text-meta">O número que mandar a mensagem passa a ser o seu para entrar no AKOP Pro.</p>
                            @else
                                <form id="whatsapp-pairing-form" class="mt-auto flex flex-wrap items-end justify-end gap-4 border-t border-line pt-5">
                                    @csrf

                                    {{-- Whoever sends the code signs in as this
                                         account (StoreWhatsappPairingRequest). --}}
                                    @if ($user->hasPassword())
                                        <x-forms.field label="Sua senha" for="whatsapp-pairing-password" class="min-w-48 flex-1">
                                            <x-forms.input id="whatsapp-pairing-password" name="current_password" type="password" autocomplete="current-password" />
                                        </x-forms.field>
                                    @endif

                                    <x-forms.button data-ak-ajax="whatsapp-pairing-form"
                                        data-ak-action="{{ route('profile.whatsapp.pairing.store', $user) }}">
                                        Cadastrar meu telefone
                                        <x-heroicon-o-arrow-right />
                                    </x-forms.button>
                                </form>
                            @endif
                            @break

                        {{-- ─── Conexão · the direct connection, for every WhatsApp ───── --}}
                        @case('connect')
                            <div class="flex flex-col gap-2">
                                <h2 class="font-display text-2xl font-semibold leading-tight tracking-[-0.02em] text-ink">Conecte seu WhatsApp</h2>
                                <p class="text-body">
                                    Do mesmo jeito para o WhatsApp e para o WhatsApp Business: o AKOP Pro entra como um aparelho
                                    conectado ao <span class="font-semibold text-ink">{{ $handset }}</span>, como o WhatsApp Web.
                                    O app continua no seu celular, e as conversas com os seus clientes passam a entrar sozinhas no
                                    histórico de cada um.
                                </p>
                                @if ($historyOff)
                                    <p class="text-sm text-muted">
                                        Sua empresa decidiu não importar as conversas antigas: só as mensagens a partir da conexão entram.
                                    </p>
                                @endif
                            </div>

                            <x-whatsapp.linked-offer :user="$user" />
                            @break

                        {{-- ─── Reconnecting a line connected through Meta ── --}}
                        @case('reconnect')
                            <div class="flex flex-col gap-6 group-data-[signup-open=true]/signup:hidden">
                                <div class="flex flex-col gap-2">
                                    <h2 class="font-display text-2xl font-semibold leading-tight tracking-[-0.02em] text-ink">
                                        @if ($lineState === 'token_expired')
                                            A conexão com o AKOP Pro expirou
                                        @else
                                            Seu WhatsApp está sem sinal
                                        @endif
                                    </h2>
                                    @if ($lineState === 'token_expired')
                                        <p class="text-body">Reconecte o mesmo número, {{ $handset }}, para voltar a enviar mensagens. Nenhuma conversa é perdida.</p>
                                    @else
                                        <p class="text-body">
                                            Nada chega do {{ $handset }} há mais de {{ DashboardOverviewService::SILENT_AFTER_DAYS }} dias.
                                            Abra o WhatsApp Business nesse celular; se a conexão já tiver caído, reconecte o mesmo número aqui.
                                            Nenhuma conversa é perdida.
                                        </p>
                                    @endif
                                </div>

                                @if ($decided)
                                    {{-- Keyed by the answer, so changing it through
                                         "Alterar" shows too. --}}
                                    <div data-ak-step-key="history:{{ (int) $organization->import_whatsapp_history }}"
                                        class="text-sm text-muted motion-safe:data-[entered=true]:animate-step-settle">
                                        <span class="font-semibold text-ink">
                                            Histórico: {{ $organization->import_whatsapp_history ? 'importar as conversas do celular' : 'não importar' }}.
                                        </span>
                                        Decidido por {{ $organization->historyImportDecidedBy?->name ?? 'um administrador' }}
                                        em {{ $organization->import_whatsapp_history_decided_at->format('d/m/Y \à\s H:i') }}.
                                        @if ($canDecide)
                                            <x-forms.button type="button" variant="link" class="ml-1 text-xs"
                                                data-ak-toggle="whatsapp-history-change" data-ak-toggle-classes="hidden">
                                                Alterar
                                            </x-forms.button>
                                            <div id="whatsapp-history-change" class="mt-3 hidden">
                                                <x-whatsapp.history-choices :organization="$organization" data-ak-wa-history-choices />
                                            </div>
                                        @endif
                                    </div>
                                @elseif ($canDecide)
                                    {{-- A line from before the decision existed: the
                                         reconnection still waits on it. --}}
                                    <div class="flex flex-col gap-2">
                                        <div class="text-sm font-semibold text-ink">Importar as conversas que já estão no celular?</div>
                                        <x-whatsapp.history-choices :organization="$organization" data-ak-wa-history-choices />
                                    </div>
                                @endif

                                @if ($signupConfigured)
                                    {{-- The number, because the popup cannot be told
                                         which one to accept and any other is refused
                                         afterwards (ConnectWhatsappAccount). --}}
                                    <ol class="flex flex-col gap-2.5 rounded-card bg-raised p-4 text-sm text-body">
                                        <li class="flex gap-3">
                                            <span class="grid size-5.5 shrink-0 place-items-center rounded-full bg-surface font-mono text-xs font-bold text-accent">1</span>
                                            A Meta vai pedir login do Facebook — o mesmo da primeira conexão.
                                        </li>
                                        <li class="flex gap-3">
                                            <span class="grid size-5.5 shrink-0 place-items-center rounded-full bg-surface font-mono text-xs font-bold text-accent">2</span>
                                            <span>Reconecte o número <span class="font-semibold text-ink">{{ $handset }}</span>. Outro número é recusado.</span>
                                        </li>
                                    </ol>

                                    <div @if ($decided) data-ak-step-key="connect:ready" @endif
                                        class="mt-auto flex flex-wrap items-center justify-end gap-3 border-t border-line pt-5 motion-safe:data-[entered=true]:animate-step-rise">
                                        @unless ($decided)
                                            <span class="text-xs text-hot-ink">
                                                {{ $canDecide ? 'Escolha uma opção acima para liberar o botão.' : 'Espera a decisão do administrador sobre o histórico.' }}
                                            </span>
                                        @endunless
                                        {{-- `type="button"` is right here: this button
                                             is in no form and opens Meta's popup through
                                             a click listener. Disabled until the decision
                                             is on record — what enables it is the
                                             server's re-render, never the JS alone. --}}
                                        <x-forms.button type="button" data-ak-wa-signup-start :disabled="! $decided">
                                            Reconectar
                                            <x-heroicon-o-arrow-top-right-on-square />
                                        </x-forms.button>
                                    </div>
                                @elseif ($user->isSuperadmin())
                                    <div class="rounded-field border border-hot-line bg-hot-soft px-3 py-2.5 text-sm text-hot-ink">
                                        Defina <code class="font-mono text-xs">WHATSAPP_SIGNUP_CONFIG_ID</code> no
                                        <code class="font-mono text-xs">.env</code> — o id da configuração de Cadastro
                                        Incorporado, com o Coexistence habilitado.
                                    </div>
                                @else
                                    <p class="text-sm text-muted">
                                        A conexão com a Meta ainda não está configurada. Avise o suporte do AKOP Pro.
                                    </p>
                                @endif
                            </div>

                            {{-- Meta's popup is open. `whatsapp-signup.js` marks the
                                 root, and clears the mark when the popup closes with
                                 or without a result. --}}
                            @if ($signupConfigured)
                                <div class="hidden flex-col gap-6 group-data-[signup-open=true]/signup:flex">
                                    <div class="flex flex-col gap-2">
                                        <h2 class="font-display text-2xl font-semibold leading-tight tracking-[-0.02em] text-ink">Termine na janela da Meta</h2>
                                        <p class="text-body">Deixe esta tela aberta. Ela avança sozinha quando a Meta confirmar a conexão.</p>
                                    </div>

                                    <div role="status" class="flex items-center gap-3.5 rounded-card border border-accent-line bg-accent-soft/40 px-4 py-3.5">
                                        <span class="size-2.5 shrink-0 animate-pulse rounded-full bg-accent motion-reduce:animate-none"></span>
                                        <div>
                                            <div class="text-sm font-semibold text-ink">Janela da Meta aberta</div>
                                            <div class="text-xs text-muted">Esperando você terminar por lá…</div>
                                        </div>
                                    </div>

                                    <ul class="flex flex-col gap-2 text-sm text-body">
                                        <li class="flex gap-2.5"><span class="mt-2 size-1.5 shrink-0 rounded-full bg-accent"></span>Entre com a conta que administra o portfólio da empresa.</li>
                                        <li class="flex gap-2.5"><span class="mt-2 size-1.5 shrink-0 rounded-full bg-accent"></span><span>Escolha o número <span class="font-semibold text-ink">{{ $handset }}</span>.</span></li>
                                    </ul>

                                    <div class="flex flex-wrap items-center justify-between gap-3.5 rounded-card bg-raised p-4">
                                        <div class="min-w-56 flex-1">
                                            <div class="text-sm font-semibold text-ink">A janela não abriu?</div>
                                            <div class="text-xs text-muted">Alguns navegadores bloqueiam janelas novas. Libere pop-ups para o AKOP Pro e tente de novo.</div>
                                        </div>
                                        <x-forms.button type="button" variant="ghost" data-ak-wa-signup-start>Abrir de novo</x-forms.button>
                                    </div>
                                </div>
                            @endif
                            @break

                        {{-- ─── the direct connection · pairing ────────────────────────── --}}
                        @case('linked-pairing')
                            <div class="flex flex-col gap-2">
                                <h2 class="font-display text-2xl font-semibold leading-tight tracking-[-0.02em] text-ink">Conecte seu WhatsApp</h2>
                                <p class="text-body">
                                    No WhatsApp de <span class="font-semibold text-ink">{{ $handset }}</span>, abra
                                    <span class="font-semibold text-ink">Aparelhos conectados → Conectar aparelho</span>.
                                    <span class="pointer-coarse:hidden">Use uma das opções abaixo.</span>
                                </p>
                            </div>

                            {{-- Both at once, not behind tabs: this screen polls,
                                 and a tab picked in the browser would snap back on
                                 every re-render. On a phone the QR Code goes — it
                                 is on the very handset that would have to scan it
                                 — and the code is all there is. The pointer, not
                                 the width, says which, as on the pairing step. --}}
                            <div class="grid gap-6 lg:grid-cols-[auto_minmax(0,1fr)]">
                                <div class="flex flex-col gap-2 pointer-coarse:hidden">
                                    <h3 class="text-sm font-semibold text-ink">Escaneie o QR Code</h3>
                                    @if ($linkedQr)
                                        <img src="{{ $linkedQr }}" alt="QR Code para conectar seu WhatsApp"
                                            width="208" height="208" class="size-52 rounded-field border border-line bg-white" />
                                        <p class="text-xs text-muted">Se renova sozinho enquanto você conecta.</p>
                                    @else
                                        <p role="status" class="text-sm text-muted">O QR Code não está disponível agora. Aguarde a atualização ou use o código.</p>
                                    @endif
                                </div>

                                <div class="flex min-w-0 flex-col gap-2">
                                    <h3 class="text-sm font-semibold text-ink">
                                        <span class="pointer-coarse:hidden">Ou digite o código</span>
                                        <span class="hidden pointer-coarse:inline">Copie o código</span>
                                    </h3>
                                    @if ($linkedCode)
                                        {{-- The letters copy on a tap, because picking eight
                                             boxes out one by one on a phone is the whole
                                             difficulty; the button under them is the same
                                             act for a keyboard and a screen reader, so the
                                             boxes stay a picture of the code. --}}
                                        <div aria-label="Código {{ $linkedCode }}" title="Toque para copiar"
                                            data-ak-copy-text="{{ $linkedCode }}" data-ak-copy-message="Código copiado. Cole no WhatsApp"
                                            class="flex cursor-pointer flex-wrap gap-1.5 select-all">
                                            @foreach (str_split($linkedCode) as $character)
                                                <span class="grid h-13 w-10 place-items-center rounded-field border border-accent-line bg-accent-soft font-mono text-xl font-bold text-ink">{{ $character }}</span>
                                            @endforeach
                                        </div>
                                        <x-forms.button type="button" variant="ghost" class="self-start"
                                            data-ak-copy-text="{{ $linkedCode }}" data-ak-copy-message="Código copiado. Cole no WhatsApp">
                                            <x-heroicon-o-clipboard-document />
                                            Copiar código
                                        </x-forms.button>
                                    @else
                                        <p role="status" class="text-sm text-muted">
                                            O código ainda não está disponível.
                                            <span class="pointer-coarse:hidden">Você pode usar o QR Code.</span>
                                            <span class="hidden pointer-coarse:inline">Ele aparece aqui em instantes.</span>
                                        </p>
                                    @endif
                                    <p class="text-sm text-body">
                                        Toque em <span class="font-semibold text-ink">Conectar com número de telefone</span> no WhatsApp e
                                        <span class="pointer-coarse:hidden">digite este código.</span>
                                        <span class="hidden pointer-coarse:inline">cole este código.</span>
                                    </p>
                                </div>
                            </div>

                            <div role="status" class="flex items-center gap-3.5 rounded-card border border-dashed border-accent-line px-4 py-3.5">
                                <span class="size-2.5 shrink-0 animate-pulse rounded-full bg-accent motion-reduce:animate-none"></span>
                                <div>
                                    <div class="text-sm font-semibold text-ink">Esperando o celular…</div>
                                    <div class="text-xs text-muted">O aparelho aparece como "Google Chrome (macOS)". Você tem até 3 minutos para conectar.</div>
                                </div>
                            </div>

                            <form id="linked-device-destroy-form" class="mt-auto flex justify-end border-t border-line pt-5">
                                @csrf
                                @method('DELETE')

                                <x-forms.button variant="ghost" data-ak-ajax="linked-device-destroy-form"
                                    data-ak-action="{{ route('profile.linked-device.destroy', $user) }}">
                                    Cancelar
                                </x-forms.button>
                            </form>
                            @break

                        {{-- ─── the direct connection · stopped reading ───────────────── --}}
                        @case('linked-stopped')
                            <div class="flex flex-col gap-2">
                                <h2 class="font-display text-2xl font-semibold leading-tight tracking-[-0.02em] text-ink">O AKOP Pro parou de ler o seu WhatsApp</h2>
                                <p class="text-body">
                                    As conversas deste WhatsApp não estão entrando no AKOP Pro agora. Desconecte e conecte de novo
                                    daqui a pouco; se continuar assim, fale com o suporte do AKOP Pro.
                                </p>
                            </div>

                            <form id="linked-device-destroy-form" class="mt-auto flex justify-end border-t border-line pt-5">
                                @csrf
                                @method('DELETE')

                                <x-forms.button variant="ghost" data-ak-ajax="linked-device-destroy-form"
                                    data-ak-action="{{ route('profile.linked-device.destroy', $user) }}">
                                    Desconectar o WhatsApp
                                </x-forms.button>
                            </form>
                            @break

                        {{-- ─── the direct connection · held by a fleet stop ──────────── --}}
                        {{-- No Desconectar: the resume brings exactly these
                             devices back, and disconnecting would end one it
                             was about to revive. --}}
                        @case('linked-held')
                            <div class="flex flex-col gap-2">
                                <h2 class="font-display text-2xl font-semibold leading-tight tracking-[-0.02em] text-ink">A leitura do seu WhatsApp está pausada</h2>
                                <p class="text-body">
                                    O AKOP Pro pausou a leitura de todos os WhatsApps conectados, por precaução. Ela volta assim que
                                    liberarmos, sem você fazer nada, e as conversas desse intervalo continuam no seu celular.
                                </p>
                            </div>

                            <div class="mt-auto flex justify-end border-t border-line pt-5">
                                <x-forms.button type="button" data-close>Entendi</x-forms.button>
                            </div>
                            @break

                        {{-- ─── Nobody new connects while the channel is off ── --}}
                        @case('unavailable')
                            <div class="flex flex-col gap-2">
                                <h2 class="font-display text-2xl font-semibold leading-tight tracking-[-0.02em] text-ink">A conexão do WhatsApp está pausada</h2>
                                <p class="text-body">
                                    Por enquanto não dá para conectar um WhatsApp novo ao AKOP Pro. Avisamos por aqui quando voltar.
                                    O seu telefone, <span class="font-semibold text-ink">{{ $handset }}</span>, já está confirmado:
                                    você continua entrando no site e recebendo avisos por ele.
                                </p>
                            </div>

                            <div class="mt-auto flex justify-end border-t border-line pt-5">
                                <x-forms.button type="button" data-close>Entendi</x-forms.button>
                            </div>
                            @break

                        {{-- ─── Pronto ───────────────────────────────────── --}}
                        @case('done')
                            <span data-ak-step-key="done:tick"
                                class="grid size-14 place-items-center rounded-full bg-good text-surface motion-safe:data-[entered=true]:animate-step-tick">
                                <x-heroicon-s-check class="size-7" />
                            </span>

                            <div class="flex flex-col gap-2">
                                <h2 class="font-display text-2xl font-semibold leading-tight tracking-[-0.02em] text-ink">Seu WhatsApp está no AKOP Pro</h2>
                                <p class="text-body">Daqui em diante tudo acontece sozinho.</p>
                            </div>

                            <ul class="flex flex-col rounded-card border border-good-line">
                                <li class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-b border-line px-4 py-3">
                                    <span class="flex items-center gap-2.5 text-sm font-semibold text-ink"><x-heroicon-s-check-circle class="size-icon text-good" />Telefone confirmado</span>
                                    <span class="text-sm text-muted">{{ $handset }}</span>
                                </li>
                                <li class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 px-4 py-3">
                                    <span class="flex items-center gap-2.5 text-sm font-semibold text-ink"><x-heroicon-s-check-circle class="size-icon text-good" />{{ $linkedConnected ? 'Conectado como aparelho' : 'Conectado ao AKOP Pro' }}</span>
                                    <span class="text-sm text-muted">
                                        {{ $linkedConnected ? 'aparece como "Google Chrome (macOS)"' : $businessNumber?->display_phone_number }}
                                    </span>
                                </li>
                            </ul>

                            @if ($linkedTriage)
                                {{-- The one thing left after pairing by the direct connection: which
                                     chats stay out. Said with its deadline, because past
                                     it the history is dropped and every chat enters as it
                                     arrives — silence must not read as consent. --}}
                                <div class="flex flex-wrap items-center gap-3 rounded-field border border-accent-line bg-accent-soft px-4 py-3">
                                    {{-- One item with a basis: the button wraps
                                         below on a phone, the icon stays with the
                                         sentence. --}}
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

                            <div class="grid gap-2.5 sm:grid-cols-3">
                                <div class="flex flex-col gap-1.5 rounded-card bg-raised p-3.5">
                                    <x-heroicon-o-chat-bubble-left class="size-icon-lg text-accent" />
                                    <span class="text-sm font-semibold text-ink">Conversas no histórico</span>
                                    <span class="text-xs text-muted">Cada cliente com a sua linha do tempo.</span>
                                </div>
                                <div class="flex flex-col gap-1.5 rounded-card bg-raised p-3.5">
                                    <x-heroicon-o-bell class="size-icon-lg text-accent" />
                                    <span class="text-sm font-semibold text-ink">Avisos no WhatsApp</span>
                                    <span class="text-xs text-muted">Quando um cliente esfriar{{ $user->receivesDeliveryNotices() ? ' ou uma mensagem não for entregue' : '' }}.</span>
                                </div>
                                <div class="flex flex-col gap-1.5 rounded-card bg-raised p-3.5">
                                    <x-heroicon-o-magnifying-glass class="size-icon-lg text-accent" />
                                    <span class="text-sm font-semibold text-ink">Pergunte pelo celular</span>
                                    <span class="text-xs text-muted">Sobre qualquer cliente, pelo nome.</span>
                                </div>
                            </div>

                            <div class="mt-auto flex justify-end border-t border-line pt-5">
                                <x-forms.button type="button" data-close>
                                    Ir para o painel
                                    <x-heroicon-o-arrow-right />
                                </x-forms.button>
                            </div>
                            @break
                    @endswitch
                </div>
            </section>
        </div>
    @endif
</div>
