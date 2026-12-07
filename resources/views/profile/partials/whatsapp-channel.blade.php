<div id="{{ $slotId }}">

    @if (blank($assistantNumber))
        {{-- An empty state nobody here can act on stays plain text (CLAUDE.md):
             this is our own configuration missing, not something the
             salesperson can fix. --}}
        <div class="text-sm text-muted">
            Os avisos por WhatsApp ainda não estão disponíveis nesta instalação.
        </div>
    @elseif ($paired)
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
            <x-heroicon-o-check-circle class="size-icon shrink-0 text-good" />
            <span class="text-sm font-medium text-ink">{{ \App\Support\WhatsApp\PhoneNumber::display($user->whatsapp_number) }}</span>
            <span class="text-sm text-muted">confirmado em {{ $user->whatsapp_verified_at->format('d/m/Y') }}</span>
        </div>

        {{-- The two connections are one handset but not one fact, and the
             difference decides what the salesperson can expect. Paired, the
             assistant answers. Connected to the WABA as well, their customer
             conversations reach the timeline. Saying only "conectado" reads as
             both — and connecting the second is the home's setup card's job. --}}
        @if ($businessNumber)
            <div class="mt-1 text-sm text-muted">
                Suas conversas com clientes entram no AKOP Pro por este número, pela conexão oficial da Meta.
            </div>
        @elseif ($linkedDevice)
            {{-- Says which channel reads the line, and how to recognize it on
                 the phone: the device's name there is not ours to choose. --}}
            <div class="mt-1 text-sm text-muted">
                Suas conversas com clientes entram no AKOP Pro por um aparelho conectado, que aparece como
                "Google Chrome (macOS)" em Aparelhos conectados.
            </div>
        @else
            <div class="mt-1 text-sm text-muted">
                Suas conversas com clientes ainda não entram no AKOP Pro.
                <a href="{{ route('profile.show', $user) }}" class="font-medium text-accent">Conecte na Visão geral</a>.
            </div>
        @endif

        <form id="whatsapp-notices-form" class="mt-4">
            @csrf
            @method('PATCH')

            {{-- The switch is the whole form: there is nothing else to fill in,
                 so flipping it saves right away instead of waiting for a Salvar
                 that would sit alone under a single control. --}}
            <span class="hidden" data-ak-ajax="whatsapp-notices-form"
                data-ak-action="{{ route('profile.whatsapp.notices.update', $user) }}"></span>

            <x-forms.switch name="whatsapp_notices" :checked="$user->whatsapp_notices" data-ak-auto-submit
                label="Receber avisos sobre meus clientes" />
        </form>

        <div class="mt-2 text-sm text-muted">
            Clientes parados há mais de uma semana, e mensagens suas que não chegaram ao destinatário.
            Você também pode perguntar coisas por lá — mande <span class="font-mono text-ink">AJUDA</span> para ver o que eu respondo.
        </div>

        {{-- The hardened mode: password and handset. Described by what it is
             for rather than as a "second factor" — signing in from the handset
             alone is the default now, and this is what an owner with a client
             base worth stealing should turn on. Inbound and therefore free.
             ProfileController refuses it with no password, which would leave
             no way in at all. --}}
        <form id="whatsapp-two-factor-form" class="mt-4 border-t border-line pt-4">
            @csrf
            @method('PATCH')

            @if ($user->whatsapp_two_factor && $user->hasPassword())
                {{-- On, it is not a switch: turning it off takes the password
                     (UpdateWhatsappTwoFactorRequest). The field is left out of
                     the form, and absent is off. --}}
                <div class="flex items-center justify-between gap-3">
                    <span class="text-sm font-medium text-ink">Modo protegido ligado: senha e celular</span>
                    <x-forms.button type="button" variant="ghost" class="text-xs!"
                        data-ak-toggle="whatsapp-two-factor-fields" data-ak-toggle-classes="hidden">
                        Desligar
                    </x-forms.button>
                </div>

                <div id="whatsapp-two-factor-fields" class="mt-3 hidden">
                    <x-forms.field label="Sua senha" for="whatsapp-two-factor-password">
                        <x-forms.input id="whatsapp-two-factor-password" name="current_password" type="password" autocomplete="current-password" />
                    </x-forms.field>

                    <x-forms.button class="mt-3" data-ak-ajax="whatsapp-two-factor-form"
                        data-ak-action="{{ route('profile.whatsapp.two-factor.update', $user) }}">
                        Desligar o modo protegido
                    </x-forms.button>
                </div>
            @else
                <span class="hidden" data-ak-ajax="whatsapp-two-factor-form"
                    data-ak-action="{{ route('profile.whatsapp.two-factor.update', $user) }}"></span>

                <x-forms.switch name="whatsapp_two_factor" :checked="$user->whatsapp_two_factor" data-ak-auto-submit
                    label="Modo protegido: senha e celular" />
            @endif
        </form>

        <div class="mt-2 text-sm text-muted">
            Ligado, entrar no site pede a sua senha e depois uma confirmação por aqui — e entrar só
            pelo WhatsApp deixa de funcionar na sua conta. Vale ligar se a sua carteira de clientes é
            algo que alguém gostaria de levar.
            @unless ($user->hasPassword())
                Para ligar, crie uma senha antes, em Senha.
            @endunless
            Desconectar este número desliga o modo junto — ninguém fica trancado para fora da própria
            conta.
        </div>

        @if ($user->hasWayInWithoutHandset())
            <form id="whatsapp-unpair-form" class="mt-4">
                @csrf
                @method('DELETE')

                @if ($user->hasPassword())
                    <x-forms.button type="button" variant="ghost" class="text-xs!"
                        data-ak-toggle="whatsapp-unpair-fields" data-ak-toggle-classes="hidden">
                        Desconectar este número
                    </x-forms.button>

                    <div id="whatsapp-unpair-fields" class="mt-3 hidden">
                        <x-forms.field label="Sua senha" for="whatsapp-unpair-password">
                            <x-forms.input id="whatsapp-unpair-password" name="current_password" type="password" autocomplete="current-password" />
                        </x-forms.field>

                        <x-forms.button class="mt-3" data-ak-ajax="whatsapp-unpair-form"
                            data-ak-action="{{ route('profile.whatsapp.destroy', $user) }}">
                            Desconectar
                        </x-forms.button>
                    </div>
                @else
                    <x-forms.button variant="ghost" class="text-xs!" data-ak-ajax="whatsapp-unpair-form"
                        data-ak-action="{{ route('profile.whatsapp.destroy', $user) }}">
                        Desconectar este número
                    </x-forms.button>
                @endif
            </form>
        @else
            {{-- Said instead of offering the button: with no password and no
                 confirmed e-mail, this number is the only way into the account. --}}
            <p class="mt-4 text-xs text-muted">
                Para poder desconectar este número, crie uma senha (em Senha) ou confirme um e-mail
                (em E-mail) — hoje ele é a única forma de entrar na sua conta.
            </p>
        @endif
    @else
        {{-- Registering the handset is the first step of the setup card on the
             home, next to the step that follows it; this modal only holds what
             there is to adjust once it is done. --}}
        <div class="text-sm text-muted">
            Cadastre e confirme seu telefone na Visão geral: é com ele que você entra no site, recebe avisos
            sobre os seus clientes e pergunta sobre eles pelo WhatsApp.
        </div>

        <x-forms.button variant="ghost" class="mt-3 text-xs!" href="{{ route('profile.show', $user) }}">
            Ir para a Visão geral
        </x-forms.button>
    @endif
</div>
