<x-dialog-header>Sua conta</x-dialog-header>

<div class="max-h-[75vh] overflow-y-auto px-5 py-5">
    {{-- avatar and name are independent inline edits — each saves the moment
         it is confirmed, so there is no surrounding "profile-form" or Salvar
         button here anymore. The e-mail looks like one and is not: saving it
         mails a code, and the address changes only when the code comes back. --}}
    <div class="flex flex-col items-center">
        <form id="avatar-form">
            @csrf
            @method('PATCH')

            <x-forms.avatar name="avatar" :src="$user->avatarUrl()" :initials="$user->initials()"
                :auto-submit-form="'avatar-form'" :auto-submit-action="route('profile.update', $user)"
                hint="PNG, JPG ou WEBP, até 2 MB." />
        </form>

        <div class="mt-3">
            <x-forms.inline-edit name="name" :value="$user->name" :action="route('profile.update', $user)"
                form-id="name-inline-form" class="font-display text-lg font-semibold text-ink" />
        </div>

        <x-profile.email-address :user="$user" />
    </div>

    {{-- password: collapsed by default — a discreet toggle instead of three
         always-visible fields most visits never touch. An account that signs
         in from its handset may have none; it gets the link that creates one
         instead (SendPasswordSetupLink), never a field that sets it here. --}}
    <div class="mt-6 border-t border-line pt-6">
        @if (! $user->hasPassword())
            <div class="font-display text-base font-semibold tracking-[-0.01em] text-ink">Senha</div>

            <div class="mt-2 text-sm text-muted">
                Você entra pelo WhatsApp e não tem senha. Ela só é necessária para o modo protegido
                (senha e celular), em Meu WhatsApp.
            </div>

            @if ($user->mailableAddress())
                <form id="password-link-form" class="mt-3">
                    @csrf

                    <x-forms.button variant="ghost" class="text-xs!" data-ak-ajax="password-link-form"
                        data-ak-action="{{ route('profile.password.link', $user) }}">
                        Receber link para criar senha
                    </x-forms.button>
                </form>
            @else
                <div class="mt-2 text-xs text-muted">
                    Para criar uma senha, confirme um e-mail acima — o link para criá-la vai para ele.
                </div>
            @endif
        @else
            <div class="flex items-center justify-between gap-3">
                <div class="font-display text-base font-semibold tracking-[-0.01em] text-ink">Senha</div>
                <x-forms.button type="button" variant="ghost" class="text-xs!"
                    data-ak-toggle="password-fields" data-ak-toggle-classes="hidden">
                    Alterar senha
                </x-forms.button>
            </div>

            <div id="password-fields" class="hidden">
                <div class="mt-3 text-sm text-muted">
                    Ao trocar a senha, você continua conectado aqui — mas sai dos outros navegadores.
                </div>

                <form id="password-form" class="mt-4 flex flex-col gap-4">
                    @csrf
                    @method('PATCH')

                    <x-forms.field label="Senha atual">
                        <x-forms.input name="current_password" type="password" autocomplete="current-password" />
                    </x-forms.field>

                    <x-forms.field label="Nova senha" hint="Pelo menos 8 caracteres.">
                        <x-forms.input name="password" type="password" autocomplete="new-password" />
                    </x-forms.field>

                    <x-forms.field label="Confirmar nova senha">
                        <x-forms.input name="password_confirmation" type="password" autocomplete="new-password" />
                    </x-forms.field>

                    <div>
                        <x-forms.button data-ak-ajax="password-form" data-ak-action="{{ route('profile.password.update', $user) }}">
                            Trocar senha
                        </x-forms.button>
                    </div>
                </form>
            </div>
        @endif
    </div>

    {{-- The lever for the notebook left open: the one way an account with no
         password ends its other sessions from the web (RevokeSessions). --}}
    <div class="mt-6 border-t border-line pt-6">
        <div class="font-display text-base font-semibold tracking-[-0.01em] text-ink">Outros dispositivos</div>

        <div class="mt-2 text-sm text-muted">
            Encerra o acesso em todos os outros navegadores. Você continua conectado aqui.
        </div>

        <form id="sessions-revoke-form" class="mt-4">
            @csrf
            @method('DELETE')

            <x-forms.button variant="ghost" class="text-xs!" data-ak-ajax="sessions-revoke-form"
                data-ak-action="{{ route('profile.sessions.destroy', $user) }}">
                Sair dos outros dispositivos
            </x-forms.button>
        </form>
    </div>

    {{-- The settings of the person's own handset once it is registered:
         notices, the hardened sign-in, disconnecting. Registering it and
         connecting the business line are the setup card on the home. --}}
    <div class="mt-6 border-t border-line pt-6">
        <div class="font-display text-base font-semibold tracking-[-0.01em] text-ink">Meu WhatsApp</div>

        <div class="mt-4">
            <x-profile.whatsapp-channel :user="$user" />
        </div>
    </div>
</div>
