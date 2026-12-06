@props([
    'options' => [],   // [['value'=>'tl','label'=>'Linha do tempo','icon'=>'chevron-up'], ...]
    'active' => null,  // valor da opção ativa
    'label' => 'Opções',
    'name' => null,    // se fornecido, emite input hidden com o valor ativo
])

<div {{ $attributes->class('inline-flex rounded-button border border-line bg-raised p-[3px]') }}
    role="tablist" aria-label="{{ $label }}"
    data-ak-segmented
    @if ($name) data-name="{{ $name }}" @endif>
    @if (count($options))
        @foreach ($options as $opt)
            @php $on = ($opt['value'] ?? null) === $active; @endphp
            <button type="button" role="tab"
                aria-selected="{{ $on ? 'true' : 'false' }}"
                @isset($opt['value']) data-value="{{ $opt['value'] }}" @endisset
                class="inline-flex h-[30px] items-center gap-[7px] whitespace-nowrap rounded-[7px] px-[14px] text-sm font-semibold text-muted transition-all duration-[180ms] ease-[cubic-bezier(.32,.72,0,1)] aria-selected:bg-surface aria-selected:text-ink aria-selected:shadow-[0_1px_2px_rgba(16,24,40,.06)] [&_svg]:size-icon">
                @isset($opt['icon'])<x-dynamic-component :component="'heroicon-o-'.$opt['icon']" />@endisset
                {{ $opt['label'] ?? '' }}
            </button>
        @endforeach
        @if ($name)
            <span data-segmented-input>
                @if ($active !== null)
                    <input type="hidden" name="{{ $name }}" value="{{ $active }}">
                @endif
            </span>
        @endif
    @else
        {{ $slot }}
    @endif
</div>
