@props(['sections'])

<nav data-ak-section-nav class="sticky top-[20px]">
    <div class="text-xs font-bold uppercase tracking-[0.05em] text-faint">Nesta página</div>
    <ul class="mt-3 flex flex-col gap-0.5 border-l border-line">
        @foreach ($sections as $section)
            <li>
                <a href="#{{ $section['id'] }}" data-section-link="{{ $section['id'] }}" data-active="false"
                    class="block border-l-2 border-transparent py-1.5 pl-3.5 text-sm text-muted no-underline transition-colors duration-150 hover:text-body data-[active=true]:border-accent data-[active=true]:font-semibold data-[active=true]:text-ink">
                    {{ $section['label'] }}
                </a>
            </li>
        @endforeach
    </ul>
</nav>
