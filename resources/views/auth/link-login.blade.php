<x-layouts.auth title="Entrar">

    {{-- Opening the link signs nobody in: a WhatsApp preview or a forward can
         fetch this page as often as it likes. Only the button spends the link
         (MagicLoginController::store). --}}
    <h1 class="text-xl font-bold tracking-[-0.01em] text-m-ink mb-2">Olá, {{ $firstName }}!</h1>
    <p class="mb-6 text-sm text-m-muted">
        Toque em Entrar para abrir o {{ config('app.name') }}. O link vale por
        {{ \App\Actions\Auth\MagicLoginLink::TTL_MINUTES }} minutos e funciona uma vez só.
    </p>

    <form id="link-login-form" novalidate>
        @csrf

        <x-forms.button class="w-full" data-ak-ajax="link-login-form"
            data-ak-action="{{ route('login.link.store', ['token' => $token]) }}">
            Entrar
        </x-forms.button>
    </form>
</x-layouts.auth>
