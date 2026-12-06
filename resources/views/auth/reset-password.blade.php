<x-layouts.auth title="Redefinir senha">

    <h1 class="text-xl font-bold tracking-[-0.01em] text-m-ink mb-6">Redefinir senha</h1>

    <form id="reset-form" novalidate>
        @csrf

        <input type="hidden" name="token" value="{{ $token }}">

        <div class="flex flex-col gap-4">
            <x-forms.field label="E-mail" for="email">
                <x-forms.input id="email" name="email" type="email" icon="envelope" :value="$email" autocomplete="email" required placeholder="seu@email.com" />
            </x-forms.field>

            <x-forms.field label="Nova senha" for="password">
                <x-forms.input id="password" name="password" type="password" icon="lock-closed" autocomplete="new-password" required placeholder="Mínimo 8 caracteres" />
            </x-forms.field>

            <x-forms.field label="Confirmar nova senha" for="password_confirmation">
                <x-forms.input id="password_confirmation" name="password_confirmation" type="password" icon="lock-closed" autocomplete="new-password" required placeholder="Repita a senha" />
            </x-forms.field>
        </div>

        <x-forms.button class="mt-6 w-full"
            data-ak-ajax="reset-form"
            data-ak-action="{{ route('password.update') }}">
            Redefinir senha
        </x-forms.button>
    </form>

</x-layouts.auth>
