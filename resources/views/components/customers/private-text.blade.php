{{-- What a WhatsApp message shows in place of its words to anybody but the
     person it is attributed to (`Interaction::textVisibleTo()`). The row around
     it stays — that a conversation happened, when and in which direction is not
     what is private. --}}
<p {{ $attributes->class('flex items-center gap-1.5 text-sm italic text-muted') }}>
    <x-heroicon-o-lock-closed class="size-icon-xs shrink-0" />
    <span>{{ \App\Models\Interaction::PRIVATE_TEXT }}</span>
</p>
