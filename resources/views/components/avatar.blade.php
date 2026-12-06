@props([
    'src' => null,
    'initials' => '?',
])

{{--
    Read-only avatar — the photo when there is one, the initials when there is not.

    The size and the text scale come from outside (`class="h-7 w-7 text-hdr-xs"`),
    because the header and the internal pages use different type scales on
    purpose (see CLAUDE.md).
--}}
<span {{ $attributes->class('inline-flex shrink-0 items-center justify-center overflow-hidden rounded-full bg-accent-soft font-bold text-accent') }}>
    @if ($src)
        <img src="{{ $src }}" alt="" class="h-full w-full object-cover">
    @else
        {{ $initials }}
    @endif
</span>
