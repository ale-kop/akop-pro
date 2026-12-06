<x-layouts.auth title="Entrar na equipe">

    @if (! $invite)
        {{-- A dead code and a mistyped one land here together, and the copy has
             to serve both without confirming which. Naming the organization
             would turn a guessed code into a way to discover who uses AKOP
             Pro. --}}
        <h1 class="text-xl font-bold tracking-[-0.01em] text-m-ink mb-2">Convite indisponível</h1>
        <p class="mb-6 text-sm text-m-muted">
            Este link não está mais válido. Links de equipe podem ser trocados pelo administrador
            a qualquer momento — peça o link atual para quem te chamou.
        </p>

        <a href="{{ route('login.create') }}" class="text-sm font-medium text-m-ink underline">
            Já tenho conta
        </a>
    @elseif ($alreadyMember)
        <h1 class="text-xl font-bold tracking-[-0.01em] text-m-ink mb-2">Você já faz parte dessa equipe</h1>
        <p class="mb-6 text-sm text-m-muted">
            Sua conta já está na {{ $organization?->name }}. Não há nada a fazer por aqui.
        </p>

        <a href="{{ route('home') }}" class="text-sm font-medium text-m-ink underline">Ir para o AKOP Pro</a>
    @elseif ($signedIn)
        {{-- One person, one organization: changing it happens on the handset,
             where the move says what stays behind before anything changes.
             No form here — it would make a second account, not a move. --}}
        <h1 class="text-xl font-bold tracking-[-0.01em] text-m-ink mb-2">
            Entrar na equipe da {{ $organization?->name }}
        </h1>
        <p class="mb-6 text-sm text-m-muted">
            Você já tem conta no AKOP Pro, em outra organização. Para trocar para esta equipe, mande o
            convite pelo WhatsApp do celular da sua conta — lá eu te digo o que muda antes de trocar.
        </p>

        @if ($invite->whatsappUrl())
            <a href="{{ $invite->whatsappUrl() }}" target="_blank" rel="noopener noreferrer"
                class="flex h-control w-full items-center justify-center rounded-button bg-m-ink px-4 text-sm font-semibold text-white no-underline">
                Entrar pelo WhatsApp
            </a>
        @endif
    @else
        {{-- The page creates nothing: joining happens in the WhatsApp
             conversation the button opens, which binds the handset as the way
             in. No form — every account is created from a handset. --}}
        <h1 class="text-xl font-bold tracking-[-0.01em] text-m-ink mb-2">
            Entrar na equipe da {{ $organization?->name }}
        </h1>
        <p class="mb-6 text-sm text-m-muted">
            Você entra pelo WhatsApp: toque no botão, envie a mensagem que já vem escrita e diga o seu
            nome. A partir daí, este número é como você entra no {{ config('app.name') }}.
        </p>

        @if ($invite->whatsappUrl())
            <a href="{{ $invite->whatsappUrl() }}" target="_blank" rel="noopener noreferrer"
                class="flex h-control w-full items-center justify-center rounded-button bg-m-ink px-4 text-sm font-semibold text-white no-underline">
                Entrar pelo WhatsApp
            </a>
        @else
            <div class="rounded-lg border border-m-amber/30 bg-m-amber-soft px-4 py-3 text-sm text-m-amber-deep">
                A entrada pelo WhatsApp ainda não está disponível nesta instalação.
            </div>
        @endif
    @endif

</x-layouts.auth>
