{{--
    A handset, drawn — what the WhatsApp setup shows beside a step that happens
    on the person's phone, so they see on screen what is about to appear in
    their hand.

    `chat` frames the slot as the conversation with AKOP Pro (header, the
    paper-coloured body, an optional `composer` slot at the bottom). Without it
    the slot is the whole screen, for the steps that happen outside a chat —
    the camera reading the direct connection's QR Code, the field that takes its code.

    Decorative by construction: everything it shows is also said in words
    beside it, so the frame is hidden from assistive technology.
--}}
@props(['chat' => true])

<div aria-hidden="true" {{ $attributes->class('h-[32rem] w-[15.5rem] shrink-0 rounded-[2.5rem] bg-ink p-2.5 shadow-[0_24px_50px_rgba(26,26,46,0.22)]') }}>
    <div class="flex h-full w-full flex-col overflow-hidden rounded-[1.95rem] bg-[#efece6]">
        @if ($chat)
            <div class="flex items-center gap-2.5 border-b border-line bg-surface px-3 pt-6 pb-2.5">
                <x-heroicon-o-chevron-left class="size-icon-xs text-body" />
                <img src="{{ asset('img/logo-akop-icon-lg.png') }}" alt="" width="30" height="30" class="size-7.5 rounded-full bg-surface" />
                <span class="flex flex-col leading-tight">
                    <span class="text-xs font-bold text-ink">AKOP Pro</span>
                    <span class="text-[10px] text-muted">conta comercial</span>
                </span>
            </div>

            <div class="flex flex-1 flex-col justify-end gap-2 p-3 text-xs leading-snug">
                <span class="self-center rounded-md bg-surface px-2.5 py-0.5 text-[10px] text-muted">Hoje</span>
                {{ $slot }}
            </div>

            @isset($composer)
                <div class="flex items-center gap-2 px-2 pt-2 pb-3.5">
                    {{ $composer }}
                </div>
            @endisset
        @else
            {{ $slot }}
        @endif
    </div>
</div>
