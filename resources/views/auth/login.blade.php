<x-layouts.auth title="Entrar">

    <h1 class="text-xl font-bold tracking-[-0.01em] text-m-ink mb-6">Entrar</h1>

    @if (session('status'))
        <div class="mb-5 rounded-lg border border-m-amber/30 bg-m-amber-soft px-4 py-3 text-sm text-m-amber-deep">
            {{ session('status') }}
        </div>
    @endif

    @if ($whatsappAvailable)
        {{-- First, because it is how most accounts sign in: from the handset,
             no password. The code it shows names no account — whoever answers it
             from their own WhatsApp is who comes in (ChallengeWhatsappLogin). --}}
        <form id="whatsapp-login-form" novalidate>
            @csrf
            <x-forms.button class="w-full" data-ak-ajax="whatsapp-login-form"
                data-ak-action="{{ route('login.whatsapp.store') }}">
                Entrar com WhatsApp
            </x-forms.button>
        </form>

        <div class="my-6 flex items-center gap-3 text-xs text-m-muted">
            <span class="h-px flex-1 bg-slate-200"></span>
            ou com e-mail e senha
            <span class="h-px flex-1 bg-slate-200"></span>
        </div>
    @endif

    <form id="login-form" novalidate>
        @csrf
        <div class="flex flex-col gap-4">
            <x-forms.field label="E-mail" for="email">
                <x-forms.input id="email" name="email" type="email" icon="envelope"
                    autocomplete="email" required placeholder="seu@email.com" />
            </x-forms.field>

            <x-forms.field label="Senha" for="password">
                <x-forms.input id="password" name="password" type="password" icon="lock-closed"
                    autocomplete="current-password" required placeholder="••••••••" />
            </x-forms.field>

            <div class="flex items-center justify-between">
                <x-forms.checkbox name="remember" label="Lembrar de mim" inline />
                <a href="{{ route('password.request') }}" class="text-sm text-m-muted hover:text-m-blue hover:underline">
                    Esqueci minha senha
                </a>
            </div>
        </div>

        <x-forms.button class="mt-6 w-full" :variant="$whatsappAvailable ? 'ghost' : 'primary'"
            data-ak-ajax="login-form"
            data-ak-action="{{ route('login.store') }}">
            Entrar
        </x-forms.button>

        <p class="mt-5 text-center text-sm text-m-muted">
            Não tem uma conta?
            <a href="{{ route('register.create') }}" class="font-semibold text-m-blue hover:underline">Criar conta</a>
        </p>
    </form>

</x-layouts.auth>
