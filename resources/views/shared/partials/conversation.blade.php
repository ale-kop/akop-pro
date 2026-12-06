<div id="{{ $slotId }}">
    @if (! $conversation)
        <h1 class="mb-2 text-xl font-bold tracking-[-0.01em] text-m-ink">Link indisponível</h1>
        <p class="text-sm text-m-muted">Este link está indisponível. Peça um novo link a quem compartilhou.</p>
    @elseif ($token)
        {{-- What a link preview, a scanner or an untapped forward sees: who and
             until when, never a word of the conversation. --}}
        <h1 class="mb-2 text-xl font-bold tracking-[-0.01em] text-m-ink">{{ $conversation->ownerFirstName() }} compartilhou mensagens com você</h1>
        <p class="mb-6 text-sm text-m-muted">
            O link vale até {{ $conversation->expiresAt->format('d/m \à\s H:i') }}. Quem tiver o link pode ler as mensagens
            que foram selecionadas — nada além delas.
        </p>

        <form id="shared-conversation-form" novalidate>
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">

            <x-forms.button class="w-full" data-ak-ajax="shared-conversation-form"
                data-ak-action="{{ route('shared-conversation.open') }}">
                Ver mensagens
            </x-forms.button>
        </form>
    @else
        <h1 class="text-xl font-bold tracking-[-0.01em] text-m-ink">Conversa com {{ $conversation->customerName }}</h1>
        <p class="mt-1 text-sm text-m-muted">
            Compartilhada por {{ $conversation->ownerName }} · disponível até {{ $conversation->expiresAt->format('d/m \à\s H:i') }}
        </p>

        @if ($conversation->withdrawn > 0)
            <p class="mt-4 rounded-field border border-line bg-raised px-3 py-2 text-sm text-m-muted">
                Algumas mensagens foram alteradas ou apagadas depois do compartilhamento e não aparecem aqui.
            </p>
        @endif

        <div class="mt-5 flex flex-col gap-4">
            @forelse ($conversation->messages as $message)
                <div>
                    <div class="flex items-center gap-2 text-xs text-m-muted">
                        <span class="font-semibold text-m-ink">{{ $message->outbound() ? $conversation->ownerName : $conversation->customerName }}</span>
                        <span class="font-mono">{{ $message->occurred_at?->format('d/m/Y H:i') }}</span>
                    </div>
                    <p class="mt-1 whitespace-pre-line text-sm text-m-ink">{{ $message->content }}</p>
                </div>
            @empty
                <p class="text-sm text-m-muted">Nenhuma das mensagens compartilhadas continua disponível.</p>
            @endforelse
        </div>
    @endif
</div>
