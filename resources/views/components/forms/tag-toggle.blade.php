@props([
    'name' => null,     // se fornecido, emite input hidden por tag marcada (name[])
    'options' => [],    // [['value'=>'quente','label'=>'Quente'], ...]
    'selected' => [],   // valores marcados
])

<div {{ $attributes->class('flex flex-wrap gap-2') }} data-ak-tag-toggle>
    @foreach ($options as $opt)
        @php $on = in_array($opt['value'] ?? null, (array) $selected, true); @endphp
        <button type="button"
            class="group/tag inline-flex h-8 items-center gap-[7px] rounded-full border border-line-2 bg-surface px-[13px] text-sm font-medium text-body transition-all duration-150 ease-[cubic-bezier(.32,.72,0,1)] data-[selected=true]:border-accent-line data-[selected=true]:bg-accent-soft data-[selected=true]:text-accent"
            aria-pressed="{{ $on ? 'true' : 'false' }}"
            data-selected="{{ $on ? 'true' : 'false' }}"
            data-value="{{ $opt['value'] ?? '' }}"
            @if ($name) data-name="{{ $name }}" @endif>
            <x-heroicon-o-check class="h-icon-xs w-0 opacity-0 transition-all duration-150 ease-[cubic-bezier(.32,.72,0,1)] group-data-[selected=true]/tag:w-icon-xs group-data-[selected=true]/tag:opacity-100" />
            {{ $opt['label'] ?? '' }}
        </button>
    @endforeach
    @if ($name)
        <span data-tag-inputs>
            @foreach ((array) $selected as $val)
                <input type="hidden" name="{{ $name }}[]" value="{{ $val }}">
            @endforeach
        </span>
    @endif
</div>
