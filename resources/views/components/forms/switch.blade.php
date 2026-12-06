@props([
    'name' => null,
    'value' => '1',
    'checked' => false,
    'label' => null,
    'disabled' => false,
])

<label {{ $attributes->class(['inline-flex items-center gap-[11px] cursor-pointer', 'opacity-55 pointer-events-none' => $disabled]) }}>
    <input type="checkbox" @if ($name) name="{{ $name }}" @endif value="{{ $value }}" @checked($checked) @disabled($disabled) class="peer sr-only">
    <span class="relative h-[22px] w-[38px] shrink-0 rounded-full bg-line-2 transition-colors duration-[180ms] peer-checked:bg-accent peer-focus-visible:shadow-focus
        after:absolute after:left-[3px] after:top-[3px] after:h-4 after:w-4 after:rounded-full after:bg-white after:shadow-[0_1px_2px_rgba(0,0,0,.2)] after:transition-transform after:duration-[180ms] peer-checked:after:translate-x-4"></span>
    @if ($label ?? $slot->isNotEmpty())<span class="text-sm font-medium text-ink">{{ $label ?? $slot }}</span>@endif
</label>
