{{--
    The pairing triage — `#main-modal`'s content, opened from the setup card.

    The seller unticks nothing to keep everything: the chats the history
    brought are listed, and the ones marked "pessoal" are dropped and never
    written, now or later. Everything else enters the CRM with up to six months
    of history — or with none, where the organization chose not to import
    (`imports_history`, fixed at pairing and enforced by the sidecar).

    Only the list scrolls: the content bounds itself under the dialog's own
    max-height, and every flex child down to the list carries `min-h-0`. The list is asked of the sidecar while this renders and is never
    stored; it carries push names and numbers, never a word of any message
    (spec, "Consent and the allowlist").
--}}
@php
    use App\Support\WhatsApp\PhoneNumber;
@endphp

<div class="flex max-h-[calc(100dvh-3rem)] flex-col">
<x-dialog-header eyebrow="Seu WhatsApp" class="shrink-0">Quais conversas ficam de fora?</x-dialog-header>

<form id="linked-device-triage-form" class="flex min-h-0 flex-1 flex-col gap-4 px-5 pb-5 pt-4">
    @csrf

    <p class="text-sm text-body">
        Marque as conversas pessoais — família, amigos. Elas não entram no AKOP Pro, nem agora nem depois.
        @if ($importsHistory)
            As outras entram com o histórico de até seis meses.
        @else
            Sua empresa decidiu não importar as conversas antigas: as outras entram a partir da conexão, sem o histórico.
        @endif
        Os nomes abaixo são os que cada pessoa escolheu no WhatsApp, não os da sua agenda.
    </p>

    {{-- The deadline in both modes: past it every chat is written as it
         arrives, personal ones included, and silence must not read as
         consent. --}}
    @if ($expiresAt)
        <p class="text-xs text-muted">
            @if ($importsHistory)
                Até {{ $expiresAt->format('d/m \à\s H:i') }}. Depois disso o histórico não entra, e as mensagens recebidas
                desde a conexão entram sozinhas.
            @else
                Até {{ $expiresAt->format('d/m \à\s H:i') }}. Depois disso, todas as conversas passam a entrar sozinhas,
                inclusive as pessoais.
            @endif
        </p>
    @endif

    @if ($chats === [])
        <p class="text-sm text-muted">O histórico ainda está chegando do celular. Feche e abra de novo em alguns segundos.</p>
    @else
        <div class="shrink-0 border-b border-line pb-2.5">
            <x-forms.checkbox :inline="true" data-ak-check-all="personal[]" label="Marcar todas" />
        </div>

        <div class="flex min-h-0 flex-1 flex-col overflow-y-auto">
            @foreach ($chats as $chat)
                <div class="flex items-center gap-3 border-t border-line py-2.5 first:border-t-0">
                    <x-forms.checkbox name="personal[]" value="{{ $chat['number'] }}" :inline="true"
                        aria-label="Pessoal: {{ $chat['pushName'] ?: PhoneNumber::display($chat['number']) }}" />

                    <div class="min-w-0 flex-1">
                        <div class="truncate text-sm font-medium text-ink">
                            {{ $chat['pushName'] ?: PhoneNumber::display($chat['number']) }}
                        </div>
                        <div class="truncate text-xs text-muted">
                            {{ PhoneNumber::display($chat['number']) }} · {{ $chat['count'] }} {{ $chat['count'] === 1 ? 'mensagem' : 'mensagens' }}
                            @if ($chat['lastAt'])
                                · {{ \Illuminate\Support\Carbon::createFromTimestampMs($chat['lastAt'], config('app.timezone'))->format('d/m/Y') }}
                            @endif
                        </div>
                    </div>

                    @if ($chat['known'])
                        <span class="shrink-0 rounded-full bg-good-soft px-2.5 py-1 text-xs font-medium text-good-ink">Já é cliente</span>
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    <div class="flex shrink-0 justify-end gap-2">
        <x-forms.button type="button" variant="ghost" data-close>Agora não</x-forms.button>
        <x-forms.button data-ak-ajax="linked-device-triage-form" data-ak-action="{{ route('profile.linked-device.triage.store', $user) }}">
            Pronto
        </x-forms.button>
    </div>
</form>
</div>
