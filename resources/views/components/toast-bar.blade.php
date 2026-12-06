@props([
    // 'app'        — inside <main>, docked under the breadcrumb row.
    // 'standalone' — auth/marketing, which have no navbar to dock under.
    'variant' => 'app',
])

{{--
    A toast is a second navbar, not a floating card.

    It used to be a stack of 320px cards pinned to the top-right corner, which
    put every confirmation in the one place nobody is looking: away from the
    thing that just changed, over whatever content happened to be underneath.
    As a bar it lands directly under the navigation, spans the same column the
    page content lives in, and carries its own tone — so "salvo" is read as
    green before a word of it is.

    `sticky top-0` and not `fixed`: it lives inside the page's scroll
    container, whose top edge is the bottom of the breadcrumb row, so this docks
    exactly below the row without having to know how wide the container is.
    `-mx-card` cancels `main`'s own padding to reach its edges, and the inner
    `px-card` puts the text back in line with the content underneath.

    The tone classes live here, as data attributes, rather than in `toast.js`.
    Two reasons: the palette is the design system's business and belongs in a
    template with the rest of it, and Tailwind only keeps a class it can see in
    a scanned file — built as a string in JS, every one of these would be
    purged from the stylesheet and the bar would render colourless.
--}}
<div id="toast-container" @class([
    'z-[45] flex flex-col',
    '-mx-card sticky top-0' => $variant === 'app',
    'fixed inset-x-0 top-0 z-[80]' => $variant === 'standalone',
])>
    <div id="toast-template"
        class="hidden -translate-y-2 border-b opacity-0 transition-all duration-200"
        data-tone-success="bg-good-soft border-good-line text-good-ink"
        data-tone-error="bg-bad-soft border-bad-line text-bad-ink"
        data-tone-warning="bg-hot-soft border-hot-line text-hot-ink"
        data-tone-info="bg-accent-soft border-accent-line text-accent-ink"
    >
        <div @class([
            'flex items-center gap-2.5 px-card py-2.5',
            'mx-auto w-full max-w-[1180px]' => $variant === 'standalone',
        ])>
            {{-- currentColor throughout: the tone sets the text colour once and
                 the icon, the rule and the timer all inherit it. --}}
            <span class="shrink-0 [&_svg]:size-icon">
                <span data-icon-success class="hidden"><x-heroicon-o-check-circle /></span>
                <span data-icon-warning class="hidden"><x-heroicon-o-exclamation-triangle /></span>
                <span data-icon-error class="hidden"><x-heroicon-o-x-circle /></span>
                <span data-icon-info class="hidden"><x-heroicon-o-information-circle /></span>
            </span>

            <p class="min-w-0 flex-1 text-sm leading-snug">
                <span data-slot="title" class="font-semibold empty:hidden"></span>
                <span data-slot="content" class="empty:hidden"></span>
            </p>

            <button type="button" class="shrink-0 rounded-field p-1 leading-none opacity-60 transition-opacity hover:opacity-100" aria-label="Fechar">
                <x-heroicon-o-x-mark class="size-icon" />
            </button>
        </div>

        <div class="h-0.5 bg-current/15">
            <div data-timer class="h-full bg-current/60" style="width:100%"></div>
        </div>
    </div>
</div>
