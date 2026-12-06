<div id="{{ $slotId }}">
    @if ($numbers->isEmpty() && $linkedDevices->isEmpty())
        {{-- Plain text, not a banner: the card right below is already the call
             to action, and two invitations to do the same thing read as two
             different things to do. --}}
        <p class="text-sm text-muted">Nenhum número conectado ainda.</p>
    @else
        <div>
            @foreach ($numbers as $number)
                <div class="-mx-2 flex items-center gap-3 rounded-field border-t border-line px-2 py-3.5 transition-colors first:border-t-0 hover:bg-raised">
                    <span @class([
                        'flex h-9 w-9 shrink-0 items-center justify-center rounded-field [&_svg]:size-icon',
                        'bg-accent-soft text-accent' => $number->user,
                        'bg-raised text-faint' => ! $number->user,
                    ])>
                        <x-heroicon-o-device-phone-mobile />
                    </span>

                    <div class="min-w-0 flex-1">
                        <div class="truncate text-sm font-medium text-ink">{{ $number->label() }}</div>
                        {{-- The portfolio is shown, not only compared: the badge
                             below needs a second WABA to have something to
                             disagree with, so the *first* connection — the one
                             most likely to land in a personal portfolio created
                             on the spot — would be flagged by nothing. Printed
                             here, it can be checked against Meta Business
                             Manager by eye. --}}
                        <div class="mt-0.5 truncate text-xs text-muted">
                            {{ $number->verified_name ?: 'Sem nome verificado' }} · WABA {{ $number->account?->waba_id ?? '—' }}
                            @if ($number->account?->business_id)
                                · Portfólio {{ $number->account->business_id }}
                            @endif
                        </div>
                        @unless ($number->user)
                            <div class="mt-0.5 text-xs text-muted">
                                A pessoa que usa este celular entra no AKOP Pro pelo WhatsApp dele e a linha passa a ser dela.
                            </div>
                        @endunless
                    </div>

                    {{-- Which channel reads the number: exactly one ever does
                         (spec, decision 5). --}}
                    <span class="shrink-0 rounded-full bg-raised px-2.5 py-1 text-xs font-medium text-body">Conexão oficial</span>

                    @if ($number->account?->tokenExpired())
                        {{-- The webhook keeps arriving with an expired token; only sending breaks. --}}
                        <span class="shrink-0 rounded-full bg-bad-soft px-2.5 py-1 text-xs font-medium text-bad">Conexão expirada</span>
                    @endif

                    @if ($primaryBusinessId && $number->account?->business_id && $number->account->business_id !== $primaryBusinessId)
                        {{-- Embedded Signup let this one attach to a different Meta Business Portfolio — likely a personal one created by mistake instead of the company's. --}}
                        <span class="shrink-0 rounded-full bg-hot-soft px-2.5 py-1 text-xs font-medium text-hot">Portfólio diferente</span>
                    @endif

                    {{-- A status, never an action: nobody chooses a line's owner,
                         because the owner reads every message on it. Whoever pairs
                         the handset takes it (PairSellerNumber::bind()). --}}
                    @if ($number->user)
                        <span class="hidden min-w-0 shrink-0 items-center gap-1.5 text-sm text-body sm:flex [&_svg]:size-icon-xs [&_svg]:text-faint">
                            <x-heroicon-o-user />
                            <span class="truncate">{{ $number->user->name }}</span>
                        </span>
                    @else
                        <span class="shrink-0 rounded-full bg-hot-soft px-2.5 py-1 text-xs font-medium text-hot">Sem responsável</span>
                    @endif
                </div>
            @endforeach

            @foreach ($linkedDevices as $device)
                <div class="-mx-2 flex items-center gap-3 rounded-field border-t border-line px-2 py-3.5 transition-colors first:border-t-0 hover:bg-raised">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-field bg-accent-soft text-accent [&_svg]:size-icon">
                        <x-heroicon-o-device-phone-mobile />
                    </span>

                    <div class="min-w-0 flex-1">
                        <div class="truncate text-sm font-medium text-ink">{{ \App\Support\WhatsApp\PhoneNumber::display($device->phone) }}</div>
                        <div class="mt-0.5 truncate text-xs text-muted">
                            aparece como "Google Chrome (macOS)"
                        </div>
                    </div>

                    <span class="shrink-0 rounded-full bg-accent-soft px-2.5 py-1 text-xs font-medium text-accent-ink">Aparelho conectado</span>

                    @if (! in_array($device->status, ['connected', 'reconnecting'], true))
                        <span class="shrink-0 rounded-full bg-hot-soft px-2.5 py-1 text-xs font-medium text-hot">
                            {{ $device->status === 'pairing' ? 'Pareando' : 'Parado' }}
                        </span>
                    @endif

                    @if ($device->user)
                        <span class="hidden min-w-0 shrink-0 items-center gap-1.5 text-sm text-body sm:flex [&_svg]:size-icon-xs [&_svg]:text-faint">
                            <x-heroicon-o-user />
                            <span class="truncate">{{ $device->user->name }}</span>
                        </span>
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</div>
