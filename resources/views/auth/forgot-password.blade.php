<x-layouts.auth title="Recuperar senha">

    <h1 class="text-xl font-bold tracking-[-0.01em] text-m-ink mb-2">Recuperar senha</h1>
    <p class="text-sm text-m-muted mb-6">Informe seu e-mail e enviaremos um link para redefinir sua senha.</p>

    <form id="forgot-form" novalidate>
        @csrf

        <x-forms.field label="E-mail" for="email">
            <x-forms.input id="email" name="email" type="email" icon="envelope" autocomplete="email" required placeholder="seu@email.com" />
        </x-forms.field>

        <x-forms.button class="mt-6 w-full"
            data-ak-ajax="forgot-form"
            data-ak-action="{{ route('password.email') }}">
            Enviar link
        </x-forms.button>

        <p class="mt-5 text-center text-sm text-m-muted">
            <a href="{{ route('login.create') }}" class="font-semibold text-m-blue hover:underline">Voltar ao login</a>
        </p>
    </form>

</x-layouts.auth>
