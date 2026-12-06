@props([
    'type' => 'submit',
    'variant' => 'primary',
    // Somewhere to go rather than something to submit — rendered as an <a>, so
    // it can open in a new tab (`target="_blank"`), which a button cannot.
    'href' => null,
    // Opens the control with this id — a file picker's input, in practice. It
    // renders as a <label>, which is the one element the browser lets do that
    // without a script, and keeps the look of the button it stands in for.
    'for' => null,
])

@php
    // `menu` is a row inside x-forms.dropdown: full width, left-aligned, no
    // frame. `link` is an action that reads as a link inside a sentence or a
    // row ("Copiar link", "São diferentes"): the text's own height, no frame.
    // Their spacing replaces the default rather than competing with it.
    $spacing = match ($variant) {
        'menu' => 'h-control w-full justify-start px-2.5 font-medium',
        'link' => 'justify-start font-medium',
        default => 'h-control justify-center px-4 font-semibold',
    };

    $base = 'relative inline-flex items-center gap-2 rounded-button text-sm whitespace-nowrap '.$spacing.'  transition-all duration-150 ease-[cubic-bezier(.32,.72,0,1)] disabled:opacity-50 disabled:pointer-events-none [&_svg]:h-4 [&_svg]:w-4';

    $variants = [
        'primary' => 'bg-accent text-white hover:bg-accent-press hover:shadow-btn-hover active:shadow-btn-active active:translate-y-px',
        'ghost'   => 'bg-surface text-body border border-line-2 hover:bg-raised',
        'icon'    => 'w-control px-0 bg-surface text-muted border border-line-2 hover:bg-raised hover:text-body',
        'menu'    => 'bg-transparent text-body hover:bg-raised [&_svg]:text-faint',
        'link'    => 'cursor-pointer text-accent underline underline-offset-2 hover:text-accent-press',
        'danger'  => 'bg-bad text-white hover:bg-[#a83833] hover:shadow-btn-hover active:shadow-btn-active active:translate-y-px',
    ];

    $classes = $base.' '.($variants[$variant] ?? $variants['primary']);
@endphp

@if ($for)
<label for="{{ $for }}" {{ $attributes->class($classes.' cursor-pointer') }}>
    <span data-label class="inline-flex items-center gap-2">{{ $slot }}</span>
</label>
@elseif ($href)
<a href="{{ $href }}" {{ $attributes->class($classes.' no-underline') }}>
    <span data-label class="inline-flex items-center gap-2">{{ $slot }}</span>
</a>
@else
<button type="{{ $type }}" {{ $attributes->class($classes) }}>
    <span data-spinner class="opacity-0 absolute">
        <svg class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
        </svg>
    </span>
    <span data-label class="inline-flex items-center gap-2">{{ $slot }}</span>
</button>
@endif
