<div id="{{ $slotId }}" class="flex w-full flex-col items-center">
    {{-- Saving here never writes the account's address: it mails a code to the
         one typed (VerifyEmailAddress). The field keeps showing the address the
         account has until that code comes back. --}}
    <x-forms.inline-edit name="email" type="email" :value="$user->email" :action="route('profile.email.update', $user)"
        form-id="email-inline-form" placeholder="Adicionar e-mail" aria-label="Editar e-mail"
        class="text-sm text-muted" />

    @if ($pending)
        {{-- The one tinted banner of this section: an action is outstanding and
             it happens in another app, the inbox. --}}
        <div class="mt-3 w-full rounded-field border border-accent-line bg-accent-soft px-4 py-3 text-left">
            <div class="text-sm font-medium text-ink">Confirme o novo e-mail</div>
            <div class="mt-1 text-sm text-body">
                Enviamos um código para <span class="font-medium text-ink">{{ $pending }}</span>. Ele vale por
                {{ $ttl }} minutos.
                @if (filled($user->email))
                    Até você confirmar, o e-mail da conta continua sendo {{ $user->email }}.
                @endif
            </div>

            <form id="email-confirm-form" class="mt-3 flex items-start gap-2">
                @csrf

                <x-forms.input name="code" autocomplete="one-time-code" maxlength="{{ \App\Actions\Auth\VerifyEmailAddress::CODE_LENGTH }}"
                    placeholder="Código" class="w-32 font-mono uppercase" aria-label="Código de confirmação" />

                <x-forms.button data-ak-ajax="email-confirm-form" data-ak-action="{{ route('profile.email.confirm', $user) }}">
                    Confirmar
                </x-forms.button>
            </form>

            <form id="email-resend-form" class="mt-2">
                @csrf
                @method('PATCH')
                <input type="hidden" name="email" value="{{ $pending }}">

                <x-forms.button variant="ghost" class="text-xs!" data-ak-ajax="email-resend-form"
                    data-ak-action="{{ route('profile.email.update', $user) }}">
                    Enviar outro código
                </x-forms.button>
            </form>
        </div>
    @elseif (filled($user->email) && ! $verified)
        {{-- An address nobody has proved receives nothing — recovery included
             (User::mailableAddress()). Saying so here is the only place the
             person would find out before they need it. --}}
        <div class="mt-2 flex flex-col items-center gap-1">
            <span class="text-xs text-hot-ink">E-mail não confirmado — não recebe nada, nem a recuperação de senha.</span>

            <form id="email-verify-form">
                @csrf
                @method('PATCH')
                <input type="hidden" name="email" value="{{ $user->email }}">

                <x-forms.button variant="ghost" class="text-xs!" data-ak-ajax="email-verify-form"
                    data-ak-action="{{ route('profile.email.update', $user) }}">
                    Enviar código de confirmação
                </x-forms.button>
            </form>
        </div>
    @elseif (blank($user->email))
        <div class="mt-1 text-xs text-muted">Opcional. Confirme um e-mail para recuperar a senha mesmo se perder o celular.</div>
    @endif
</div>
