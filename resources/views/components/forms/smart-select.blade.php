@props([
    'name' => null,          // se fornecido, emite input hidden (único) ou name[] (múltiplo)
    'options' => [],         // [['value'=>,'label'=>,'dot'=>?,'initials'=>?,'sub'=>?], ...]
    'selected' => [],        // valor(es) marcado(s)
    'multiple' => false,     // seleção múltipla com chips
    'placeholder' => 'Selecione…',
    'searchPlaceholder' => 'Buscar…',
    'emptyText' => 'Nada encontrado.',
])

@php
    $selectedValues = collect((array) $selected)->map(fn ($v) => (string) $v)->all();
    $isSelected = fn ($opt) => in_array((string) ($opt['value'] ?? ''), $selectedValues, true);
    $firstSelected = collect($options)->first($isSelected);
@endphp

<div {{ $attributes->class('group/ss relative w-full') }}
    data-ak-smart-select
    @if ($multiple) data-multiple @endif
    @if ($name) data-name="{{ $name }}" @endif
    data-placeholder="{{ $placeholder }}"
    data-open="false">

    {{-- Trigger (div role=button: it can hold the chip-remove buttons without nesting <button>) --}}
    <div role="button" tabindex="0" data-ss-trigger aria-haspopup="listbox" aria-expanded="false"
        class="flex min-h-10 w-full cursor-pointer select-none items-center gap-2 rounded-field border border-line-2 bg-surface px-[13px] text-left transition duration-150 ease-[cubic-bezier(.32,.72,0,1)] hover:bg-raised focus:outline-none focus-visible:shadow-focus group-data-[open=true]/ss:bg-surface group-data-[open=true]/ss:shadow-focus">
        <span data-ss-display data-placeholder="{{ $firstSelected && ! $multiple ? 'false' : 'true' }}"
            class="flex min-w-0 flex-1 flex-wrap items-center gap-1.5 py-[7px] text-sm text-ink data-[placeholder=true]:text-faint">
            @if (! $multiple)
                {{ $firstSelected['label'] ?? $placeholder }}
            @else
                {{ $selectedValues ? '' : $placeholder }}
            @endif
        </span>
        <x-heroicon-o-chevron-down data-ss-chevron
            class="size-icon shrink-0 text-faint transition-transform duration-[180ms] group-data-[open=true]/ss:rotate-180" />
    </div>

    {{-- Panel --}}
    <div data-ss-panel
        class="invisible absolute left-0 right-0 top-full z-40 mt-1.5 -translate-y-1 rounded-[11px] border border-line-2 bg-surface p-1.5 opacity-0 shadow-[0_14px_38px_rgba(16,24,40,.14)] transition duration-150 ease-[cubic-bezier(.32,.72,0,1)] group-data-[open=true]/ss:visible group-data-[open=true]/ss:translate-y-0 group-data-[open=true]/ss:opacity-100">

        <div class="mb-1.5 flex h-9 items-center gap-2 rounded-[8px] border border-line-2 px-2.5 transition duration-150 focus-within:shadow-focus">
            <x-heroicon-o-magnifying-glass class="size-icon shrink-0 text-faint" />
            <input type="text" data-ss-search placeholder="{{ $searchPlaceholder }}"
                class="w-full border-none bg-transparent text-sm text-ink placeholder:text-faint focus:outline-none focus:shadow-none">
        </div>

        <ul data-ss-list role="listbox" @if ($multiple) aria-multiselectable="true" @endif
            class="flex max-h-56 list-none flex-col gap-0.5 overflow-y-auto">
            @foreach ($options as $opt)
                <li data-ss-option role="option"
                    data-value="{{ $opt['value'] ?? '' }}"
                    data-label="{{ $opt['label'] ?? '' }}"
                    aria-selected="{{ $isSelected($opt) ? 'true' : 'false' }}"
                    class="group/opt flex min-h-9 cursor-pointer items-center gap-2.5 rounded-[8px] px-2.5 py-1.5 text-sm text-body hover:bg-raised data-[ss-active]:bg-raised">
                    @isset ($opt['dot'])
                        <span class="size-2 shrink-0 rounded-full" style="background:{{ $opt['dot'] }}"></span>
                    @endisset
                    @isset ($opt['initials'])
                        <span class="flex size-5 shrink-0 items-center justify-center rounded-full bg-accent-soft text-[9px] font-bold text-accent">{{ $opt['initials'] }}</span>
                    @endisset
                    <span data-ss-searchable class="min-w-0 flex-1 truncate group-aria-[selected=true]/opt:font-semibold group-aria-[selected=true]/opt:text-ink">
                        {{ $opt['label'] ?? '' }}
                        @isset ($opt['sub'])
                            <span class="ml-1 font-normal text-muted">{{ $opt['sub'] }}</span>
                        @endisset
                    </span>
                    <x-heroicon-o-check class="size-icon shrink-0 text-accent opacity-0 group-aria-[selected=true]/opt:opacity-100" />
                </li>
            @endforeach
        </ul>

        <div data-ss-empty class="hidden px-4 py-4 text-center text-sm text-faint">{{ $emptyText }}</div>
    </div>

    {{-- Synced inputs (no-JS fallback) --}}
    @if ($name)
        <span data-ss-inputs>
            @foreach ($selectedValues as $val)
                <input type="hidden" name="{{ $multiple ? $name.'[]' : $name }}" value="{{ $val }}">
            @endforeach
        </span>
    @endif

    {{-- Chip template (multiple selection) --}}
    @if ($multiple)
        <template data-ss-chip-template>
            <span data-ss-chip class="inline-flex h-[26px] items-center gap-1.5 rounded-full bg-accent-soft py-0 pl-2.5 pr-1 text-xs font-semibold text-accent">
                <span data-ss-chip-label></span>
                <button type="button" data-ss-chip-remove aria-label="Remover"
                    class="flex size-[18px] items-center justify-center rounded-full text-accent transition-colors hover:bg-accent-line">
                    <x-heroicon-o-x-mark class="size-3" />
                </button>
            </span>
        </template>
    @endif
</div>
