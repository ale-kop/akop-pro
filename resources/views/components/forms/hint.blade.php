@props(['variant' => 'default'])

@php
    $tones = [
        'default' => 'text-muted',
        'error'   => 'text-bad',
        'success' => 'text-good',
    ];
    $tone = $tones[$variant] ?? $tones['default'];
@endphp

<p {{ $attributes->class("mt-1.5 flex items-center gap-1.5 text-xs $tone [&_svg]:h-3.5 [&_svg]:w-3.5") }}>
    @if ($variant === 'error')
        <x-heroicon-o-exclamation-circle />
    @elseif ($variant === 'success')
        <x-heroicon-o-check-circle />
    @endif
    {{ $slot }}
</p>
