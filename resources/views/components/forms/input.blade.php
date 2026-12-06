@props([
    'type' => 'text',
    'value' => null,
    'icon' => null,      // heroicon outline name (leading), ex: "envelope"
    'prefix' => null,    // texto fixo à esquerda, ex: "R$"
    'state' => 'default',// default | error | success | disabled
    'trailing' => null,  // slot opcional à direita (ex: toggle de senha)
])

@php
    $ctrl = 'flex h-10 w-full items-center gap-2 rounded-field border bg-surface px-[13px] transition duration-150 ease-[cubic-bezier(.32,.72,0,1)]';

    $ctrl .= match ($state) {
        'error'    => ' border-bad focus-within:shadow-focus-bad',
        'success'  => ' border-good focus-within:shadow-focus-good',
        'disabled' => ' border-line-2 bg-raised pointer-events-none',
        default    => ' border-line-2 focus-within:shadow-focus',
    };
@endphp

<div class="{{ $ctrl }}">
    @if ($icon)
        <x-dynamic-component :component="'heroicon-o-'.$icon" class="size-icon shrink-0 text-faint" />
    @endif

    @if ($prefix)
        <span class="shrink-0 text-sm font-medium text-faint">{{ $prefix }}</span>
    @endif

    <input
        type="{{ $type }}"
        @if ($state === 'disabled') disabled @endif
        {{ $attributes->class([
            'block min-w-0 grow border-none bg-transparent text-sm text-ink focus:outline-none focus:shadow-none',
            'text-faint' => $state === 'disabled',
        ]) }}
        @if ($value !== null) value="{{ $value }}" @endif
    />

    {{ $trailing }}
</div>
