@props([
    'id' => null,
    'name',
    'value',
    'checked' => false,
    'label' => null,
    'description' => null,
    'disabled' => false,
])

@php $id = $id ?? $name.'-'.$value; @endphp

<label for="{{ $id }}" {{ $attributes->class([
    'group/control flex items-start gap-[11px] rounded-button border border-line-2 px-[13px] py-[11px] cursor-pointer transition-colors duration-150 ease-[cubic-bezier(.32,.72,0,1)] hover:bg-raised has-[:checked]:border-accent-line has-[:checked]:bg-accent-soft',
    'opacity-55 pointer-events-none' => $disabled,
]) }}>
    <input type="radio" id="{{ $id }}" name="{{ $name }}" value="{{ $value }}" @checked($checked) @disabled($disabled) class="sr-only">
    <span class="relative mt-px h-5 w-5 shrink-0">
        <span class="absolute inset-0 rounded-full border-[1.6px] border-line-2 transition-all duration-150 ease-[cubic-bezier(.32,.72,0,1)] group-has-[:checked]/control:border-accent group-has-[:checked]/control:bg-accent group-has-[:focus-visible]/control:shadow-focus"></span>
        <span class="absolute inset-0 m-auto h-[9px] w-[9px] scale-[.4] rounded-full bg-white opacity-0 transition-all duration-150 ease-[cubic-bezier(.32,.72,0,1)] group-has-[:checked]/control:scale-100 group-has-[:checked]/control:opacity-100"></span>
    </span>
    <span class="flex flex-col">
        <span class="text-sm font-medium text-ink">{{ $label ?? $slot }}</span>
        @if ($description)<span class="mt-0.5 text-xs text-muted">{{ $description }}</span>@endif
    </span>
</label>
