<x-layouts.auth title="Criar conta">

    <h1 class="text-xl font-bold tracking-[-0.01em] text-m-ink mb-2">Criar conta</h1>
    <p class="mb-6 text-sm text-m-muted">
        A conta do {{ config('app.name') }} nasce no seu WhatsApp: você manda uma mensagem, diz o seu
        nome e pronto — este número passa a ser como você entra.
    </p>

    @if ($signupUrl)
        {{-- Prefilled, so nobody types a keyword: tapping opens the chat with
             ENTRAR already written and one send left to do. --}}
        <a href="{{ $signupUrl }}" target="_blank" rel="noopener noreferrer"
            class="flex h-control w-full items-center justify-center rounded-button bg-m-ink px-4 text-sm font-semibold text-white no-underline">
            Criar a conta da minha empresa
        </a>
    @else
        <div class="rounded-lg border border-m-amber/30 bg-m-amber-soft px-4 py-3 text-sm text-m-amber-deep">
            O cadastro pelo WhatsApp ainda não está disponível nesta instalação.
        </div>
    @endif

    {{-- The other door, named on the same page: somebody who was invited and
         founds an organization of their own instead has to undo it later
         (ENTRAR <código>, then TROCAR). --}}
    <div class="mt-6 rounded-xl bg-m-lilac-soft px-4 py-3 text-left">
        <p class="text-sm font-semibold text-m-ink">Foi convidado para a equipe de alguém?</p>
        <p class="mt-1 text-sm text-m-muted">
            Não crie uma conta nova — abra o link que a pessoa te enviou.
        </p>
    </div>

    <p class="mt-6 text-center text-sm text-m-muted">
        Já tem conta?
        <a href="{{ route('login.create') }}" class="font-semibold text-m-blue hover:underline">Entrar</a>
    </p>

</x-layouts.auth>
