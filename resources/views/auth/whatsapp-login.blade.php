<x-layouts.auth title="{{ $unbound ? 'Entrar com WhatsApp' : 'Confirme no WhatsApp' }}">

    @if ($unbound)
        <h1 class="text-xl font-bold tracking-[-0.01em] text-m-ink mb-2">Entrar com WhatsApp</h1>
        <p class="mb-6 text-sm text-m-muted">
            Envie o código abaixo para o WhatsApp do {{ config('app.name') }}, do celular da sua conta.
            Não espere resposta por lá: depois de enviar, volte para esta tela, que ela entra sozinha.
        </p>
    @else
        <h1 class="text-xl font-bold tracking-[-0.01em] text-m-ink mb-2">Confirme no seu WhatsApp</h1>
        <p class="mb-6 text-sm text-m-muted">
            Sua senha está certa. Para terminar, envie o código abaixo para o WhatsApp do
            {{ config('app.name') }}, do celular que você conectou. Depois de enviar, volte para esta tela.
        </p>
    @endif

    <div class="rounded-lg border border-slate-100 bg-slate-50 px-4 py-5 text-center">
        <div class="font-mono text-2xl font-bold tracking-[0.25em] text-m-ink">{{ $code }}</div>
        <div class="mt-1 text-xs text-m-muted">Vale por {{ $expiresInMinutes }} minutos</div>
    </div>

    @if ($replyUrl)
        {{-- Prefilled, so nobody types a keyword: tapping opens the chat with
             "LOGIN <código>" already written and one send left to do. --}}
        <a href="{{ $replyUrl }}" target="_blank" rel="noopener noreferrer"
            class="mt-4 flex h-control w-full items-center justify-center rounded-button bg-m-ink px-4 text-sm font-semibold text-white no-underline">
            Abrir o WhatsApp
        </a>
    @else
        <div class="mt-4 rounded-lg border border-m-amber/30 bg-m-amber-soft px-4 py-3 text-sm text-m-amber-deep">
            Envie <strong>LOGIN {{ $code }}</strong> para o número do {{ config('app.name') }} no WhatsApp.
        </div>
    @endif

    {{-- The page waits here. There is nothing to push with: the confirmation
         lands on Meta's webhook, in another process, and this browser has no
         channel of its own. --}}
    <div class="mt-6 flex items-center justify-center gap-2 text-sm text-m-muted"
        data-ak-whatsapp-login="{{ route('login.whatsapp.status') }}">
        <svg class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
        </svg>
        <span data-ak-whatsapp-login-label>Esperando sua confirmação…</span>
    </div>

    @if ($unbound)
        {{-- A number with no account gets silence on WhatsApp, so the page has
             to say what that silence means — and say it the same way to
             everybody, after a minute, since it cannot know which case this is.
             Hidden until whatsapp-login.js reveals it. --}}
        <div class="mt-6 hidden rounded-lg border border-slate-100 bg-slate-50 px-4 py-3 text-sm text-m-muted"
            data-ak-whatsapp-login-no-account>
            Se nada aconteceu, esse número ainda não tem conta.
            @if ($signupUrl)
                <a href="{{ $signupUrl }}" target="_blank" rel="noopener noreferrer" class="font-semibold text-m-blue underline">Criar a conta da minha empresa</a>.
            @endif
        </div>
    @endif

    <p class="mt-6 text-center text-xs text-m-muted">
        Trocou de celular ou perdeu o acesso ao número?
        <a href="{{ route('password.request') }}" class="underline">Fale com o administrador da sua equipe.</a>
    </p>

</x-layouts.auth>
