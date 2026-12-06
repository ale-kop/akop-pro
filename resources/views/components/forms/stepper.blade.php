@props([
    'name' => null,
    'value' => 1,
    'min' => 0,
    'max' => null,
    'step' => 1,
])

<div {{ $attributes->class('inline-flex h-10 items-center overflow-hidden rounded-field border border-line-2') }}
    data-ak-stepper
    data-min="{{ $min }}"
    @if ($max !== null) data-max="{{ $max }}" @endif
    data-step="{{ $step }}">
    <button type="button" data-step-dec aria-label="Diminuir"
        class="flex h-full w-control items-center justify-center text-muted transition-colors duration-150 hover:bg-raised hover:text-body [&_svg]:h-4 [&_svg]:w-4">
        <x-heroicon-o-minus />
    </button>
    <input inputmode="numeric" data-step-val value="{{ $value }}" @if ($name) name="{{ $name }}" @endif
        class="h-full w-[52px] border-x border-line bg-transparent text-center font-mono text-ink focus:outline-none focus:shadow-none">
    <button type="button" data-step-inc aria-label="Aumentar"
        class="flex h-full w-control items-center justify-center text-muted transition-colors duration-150 hover:bg-raised hover:text-body [&_svg]:h-4 [&_svg]:w-4">
        <x-heroicon-o-plus />
    </button>
</div>
