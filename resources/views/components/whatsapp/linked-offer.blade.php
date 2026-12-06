{{--
    the direct connection, offered — how a WhatsApp comes into AKOP Pro, the WhatsApp Business
    app and the regular WhatsApp alike (owner, 2026-11-28).

    The risk is the seller's to accept, in these words and no others: the
    version agreed to is recorded with the device (`RiskNotice::version()`), so
    the paragraphs are printed whole, never summarized. Agreeing is the button
    itself — there is no checkbox to tick, and `LinkedDeviceCardTest` holds
    that absence.
--}}
@props(['user'])

@php
    use App\Support\LinkedDevice\RiskNotice;
@endphp

<div {{ $attributes->class('flex flex-col gap-4') }}>
    <div class="flex flex-col gap-2.5 rounded-card border border-hot-line bg-hot-soft p-4 text-sm text-hot-ink">
        @foreach (RiskNotice::PARAGRAPHS as $paragraph)
            <p>{{ $paragraph }}</p>
        @endforeach
    </div>

    <form id="linked-device-form" class="flex flex-col gap-4">
        @csrf

        <p class="text-sm text-muted">{{ RiskNotice::CONSENT }}</p>

        <div class="flex justify-end border-t border-line pt-5">
            <x-forms.button data-ak-ajax="linked-device-form"
                data-ak-action="{{ route('profile.linked-device.store', $user) }}">
                Conectar meu WhatsApp
                <x-heroicon-o-arrow-right />
            </x-forms.button>
        </div>
    </form>
</div>
