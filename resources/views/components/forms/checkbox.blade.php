@props([
    'name' => null,
    'value' => '1',
    'checked' => false,
    'label' => null,
    'description' => null,
    'inline' => false,   // versão compacta (só caixa + label), sem card
    'disabled' => false,
])

@php
    $indicator = 'absolute inset-0 rounded-[6px] border-[1.6px] border-line-2 transition-all duration-150 ease-[cubic-bezier(.32,.72,0,1)] group-has-[:checked]/control:border-accent group-has-[:checked]/control:bg-accent group-has-[:focus-visible]/control:shadow-focus';
    $check = 'absolute inset-0 m-auto size-icon-xs scale-50 text-white opacity-0 transition-all duration-150 ease-[cubic-bezier(.32,.72,0,1)] group-has-[:checked]/control:scale-100 group-has-[:checked]/control:opacity-100';
@endphp

@if ($inline)
    <label {{ $attributes->class('group/control inline-flex items-center gap-[11px] cursor-pointer') }}>
        <input type="checkbox" @if ($name) name="{{ $name }}" @endif value="{{ $value }}" @checked($checked) @disabled($disabled) class="sr-only">
        <span class="relative h-5 w-5 shrink-0">
            <span class="{{ $indicator }}"></span>
            <x-heroicon-o-check class="{{ $check }}" />
        </span>
        @if ($label)<span class="text-sm font-medium text-ink">{{ $label }}</span>@endif
        {{ $slot }}
    </label>
@else
    <label {{ $attributes->class([
        'group/control flex items-start gap-[11px] rounded-button border border-line-2 px-[13px] py-[11px] cursor-pointer transition-colors duration-150 ease-[cubic-bezier(.32,.72,0,1)] hover:bg-raised has-[:checked]:border-accent-line has-[:checked]:bg-accent-soft',
        'opacity-55 pointer-events-none' => $disabled,
    ]) }}>
        <input type="checkbox" @if ($name) name="{{ $name }}" @endif value="{{ $value }}" @checked($checked) @disabled($disabled) class="sr-only">
        <span class="relative mt-px h-5 w-5 shrink-0">
            <span class="{{ $indicator }}"></span>
            <x-heroicon-o-check class="{{ $check }}" />
        </span>
        <span class="flex flex-col">
            <span class="text-sm font-medium text-ink">{{ $label ?? $slot }}</span>
            @if ($description)<span class="mt-0.5 text-xs text-muted">{{ $description }}</span>@endif
        </span>
    </label>
@endif
