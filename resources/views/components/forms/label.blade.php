@props(['for' => null])

<label
    @if ($for) for="{{ $for }}" @endif
    {{ $attributes->class(['block text-xs font-semibold text-muted mb-1.5']) }}
>{{ $slot }}</label>
