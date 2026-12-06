@props([
    // Its key in `LaneColor::COLUMNS` ("late", "mon" … "sun"): what its colour
    // is stored under, and what decides its default.
    'column',
    'title',
    'date' => null,
    'count' => 0,
    'today' => false,
    'past' => false,
    'icon' => null,
])

@php
    use App\Enums\LaneColor;

    $default = LaneColor::defaultFor($column);
    $menu = "agenda-lane-{$column}-menu";
@endphp

{{--
    One column of the week's board (calendar/partials/board.blade.php):
    "Atrasadas" or a day. A pastel head — its name, the date, the count and a
    ⋮ menu to pick its colour — over a lighter body of the same hue, where the
    cards are the slot.

    The colour is `data-lane`, drawn by the server as the column's default and
    replaced by the browser's own choice (`agenda-lanes.js`, `localStorage`,
    the way the page's background is kept). Every colour is already a variant
    on the column (`LaneColor::bodyClasses()`/`headClasses()`), so a pick is
    one attribute and the board does not have to be asked for again.

    `h-full` and not a minimum: every column is as tall as the board, so a busy
    Thursday scrolls inside itself instead of making the week taller than the
    window. Weekend columns are as wide as the rest even when empty (owner,
    2026-11-11).
--}}
{{-- Today is said by the pill in the head, in the accent — not by a ring
     around the whole column as well, which was the same fact twice. --}}
<div {{ $attributes->class(['group/lane flex h-full w-76 shrink-0 flex-col overflow-hidden rounded-lane', LaneColor::bodyClasses()]) }}
    data-ak-lane="{{ $column }}" data-lane="{{ $default->value }}" data-lane-default="{{ $default->value }}">
    <div class="flex shrink-0 items-center gap-2 py-1.5 pl-3 pr-1.5 {{ LaneColor::headClasses() }}">
        {{-- A day gone by keeps its colour, quieter. --}}
        <div @class(['flex min-w-0 items-center gap-2 py-1', 'opacity-70' => $past])>
            @if ($icon)
                <x-dynamic-component :component="'heroicon-o-'.$icon" class="size-icon-lg shrink-0" />
            @endif
            <span class="font-display text-base font-semibold capitalize">{{ $title }}</span>
            @if ($date)
                <span class="font-mono text-xs opacity-80">{{ $date }}</span>
            @endif
            @if ($today)
                <span class="rounded-full bg-accent px-1.5 py-0.5 text-xs font-semibold text-white">Hoje</span>
            @endif
        </div>

        @if ($count)
            <span class="ml-auto rounded-full bg-white/60 px-2 py-0.5 font-mono text-xs font-bold">{{ $count }}</span>
        @endif

        <x-forms.dropdown :id="$menu" variant="icon" :chevron="false" align="end" width="w-[180px]"
            :class="$count ? 'shrink-0' : 'ml-auto shrink-0'"
            trigger-class="h-7! w-7! border-0! bg-transparent! text-current! opacity-0 hover:bg-white/50! hover:opacity-100 focus-visible:opacity-100 group-hover/lane:opacity-70 group-has-[:popover-open]/lane:opacity-100 [@media(hover:none)]:opacity-70">
            <x-slot:trigger>
                <x-heroicon-o-ellipsis-vertical />
                <span class="sr-only">Cor da coluna {{ $title }}</span>
            </x-slot:trigger>

            <div class="px-2.5 pb-1 pt-2 text-xs font-bold uppercase tracking-[0.05em] text-faint">Cor da coluna</div>
            <div class="flex flex-wrap gap-[9px] px-2.5 pb-2.5 pt-1.5">
                @foreach (LaneColor::cases() as $color)
                    <x-forms.swatch :label="$color->label()" :selected="$color === $default"
                        class="{{ $color->swatch() }}" data-ak-lane-color="{{ $color->value }}" />
                @endforeach
            </div>
            <div role="separator" class="my-1 h-px bg-line"></div>
            <x-forms.dropdown-item icon="arrow-uturn-left" type="button" data-ak-lane-reset>Cor padrão</x-forms.dropdown-item>
        </x-forms.dropdown>
    </div>

    {{-- The column's own scrollport. The 3px scrollbar is the app's global
         one (components/scrollbar.css). Commitments are never truncated: a
         hidden commitment is the one thing this board must not do. --}}
    <div class="flex min-h-0 flex-1 flex-col gap-2 overflow-y-auto p-2.5">
        {{ $slot }}
    </div>
</div>
