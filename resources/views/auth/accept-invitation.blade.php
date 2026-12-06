<x-layouts.auth title="Definir sua senha">

    <h1 class="text-xl font-bold tracking-[-0.01em] text-m-ink mb-2">Bem-vindo, {{ $user->name }}</h1>
    <p class="mb-6 text-sm text-m-muted">
        Defina sua senha. Ninguém mais tem acesso a ela — nem o administrador da sua equipe.
    </p>

    <form id="invitation-form" novalidate>
        @csrf

        <div class="flex flex-col gap-4">
            <x-forms.field label="E-mail">
                {{-- Read-only: the account is already tied to this address, and it
                     is what the signature was issued for. --}}
                <x-forms.input type="email" :value="$user->email" autocomplete="username" disabled />
            </x-forms.field>

            <x-forms.field label="Senha" for="password">
                <x-forms.input id="password" name="password" type="password" icon="lock-closed"
                    autocomplete="new-password" required placeholder="Mínimo 8 caracteres" />
            </x-forms.field>

            <x-forms.field label="Confirmar senha" for="password_confirmation">
                <x-forms.input id="password_confirmation" name="password_confirmation" type="password"
                    icon="lock-closed" autocomplete="new-password" required placeholder="Repita a senha" />
            </x-forms.field>
        </div>

        {{-- `fullUrl()`, not `current()`: the POST goes to the same signed URI and
             has to carry the signature along. Without it the endpoint would take
             a bare user id and set the password of any pending invitation.

             No `type="button"` either: with two password fields that would kill
             Enter silently (CLAUDE.md). The default type is already submit. --}}
        <x-forms.button class="mt-6 w-full"
            data-ak-ajax="invitation-form"
            data-ak-action="{{ request()->fullUrl() }}">
            Definir senha e entrar
        </x-forms.button>
    </form>

</x-layouts.auth>
