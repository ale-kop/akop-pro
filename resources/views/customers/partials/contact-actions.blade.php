{{-- Beside the name at the top of the panel. A `wa.me` link opens in a new
     tab (frontend.md, "A link out to WhatsApp opens in a new tab"). --}}
<div id="{{ $slotId }}" class="flex shrink-0 items-center gap-2 self-start">
    @if ($whatsappUrl)
        <x-forms.button variant="icon" :href="$whatsappUrl" target="_blank" rel="noopener noreferrer"
            class="border-good-line! bg-good-soft! text-good-ink! hover:bg-good-line!"
            aria-label="Abrir conversa no WhatsApp" title="Abrir conversa no WhatsApp">
            <x-heroicon-o-chat-bubble-oval-left />
        </x-forms.button>
    @endif

    <x-forms.button type="button" variant="icon" class="text-faint"
        data-ak-copy-text="{{ route('customers.show', $customer) }}"
        data-ak-copy-message="Link do cliente copiado."
        aria-label="Copiar o link do cliente" title="Copiar o link do cliente">
        <x-heroicon-o-link />
    </x-forms.button>
</div>
