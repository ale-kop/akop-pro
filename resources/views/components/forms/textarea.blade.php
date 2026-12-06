@props(['rows' => 4])

<textarea
    rows="{{ $rows }}"
    {{ $attributes->class([
        'block min-h-24 w-full resize-y rounded-field border border-line-2 bg-surface px-[13px] py-[11px] text-sm leading-normal text-ink',
        'transition duration-150 ease-[cubic-bezier(.32,.72,0,1)] focus:outline-none focus:shadow-focus',
        'disabled:bg-raised disabled:text-faint',
    ]) }}
>{{ $slot }}</textarea>
