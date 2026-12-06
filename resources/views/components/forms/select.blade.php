<div class="relative flex w-full items-center">
    <select {{ $attributes->class([
        'w-full appearance-none rounded-field border border-line-2 bg-surface px-[13px] pr-9 h-10 text-sm text-ink cursor-pointer',
        'transition duration-150 ease-[cubic-bezier(.32,.72,0,1)] hover:bg-raised focus:outline-none focus:shadow-focus',
        'disabled:bg-raised disabled:text-faint disabled:cursor-not-allowed',
    ]) }}>
        {{ $slot }}
    </select>
    <x-heroicon-o-chevron-down class="pointer-events-none absolute right-3 size-icon text-faint" />
</div>
