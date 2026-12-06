@props([
    'sections',
    // Where the rail it stands in for is:
    // - `page`: the organization page. Sticky above the content, hidden from
    //   `xl`, where the rail shows.
    // - `panel`: a customer's panel, in its header — never scrolled away and
    //   never over the content. Hidden once the panel is `@4xl` wide, measured
    //   on the panel itself (`@container/panel` on `[data-panel-content]`),
    //   since its width is not the window's.
    'in' => 'page',
])

{{-- "Nesta página" where the rail has no room. An ordinary x-forms.dropdown:
     it used to be a menu of its own, opened and closed by header.js's private
     `data-ak-pop` code, which only bound itself on the first render and only
     on pages with the app header. Picking a row closes the menu the way it
     closes every dropdown (header.js).

     The id carries the placement: a customer's panel can open over the
     organization page, and two menus by one id would leave the panel's
     trigger opening the page's. --}}
@if ($in === 'panel')
    <x-forms.dropdown :id="'section-nav-menu-panel'" align="end" width="w-[220px]" class="@4xl/panel:hidden"
        trigger-class="h-control! max-w-[11rem] gap-1.5! rounded-full! px-3.5! text-xs! font-medium! [&_svg]:size-icon-xs! [&_svg]:text-faint">
        <x-slot:trigger>
            <x-heroicon-o-bars-3-bottom-left />
            {{-- Down to its icon while the customer's name is in the header
                 (`data-stuck`, customer-identity.js): on a phone the name
                 needs that width more than the section's does. --}}
            <span data-current-section class="truncate group-data-[stuck=true]/identity:hidden">Nesta página</span>
        </x-slot:trigger>

        @foreach ($sections as $section)
            <x-forms.dropdown-item href="#{{ $section['id'] }}" data-section-link="{{ $section['id'] }}" data-active="false"
                class="data-[active=true]:bg-accent-soft data-[active=true]:text-ink">
                {{ $section['label'] }}
            </x-forms.dropdown-item>
        @endforeach
    </x-forms.dropdown>
@else
    <div class="sticky top-[20px] z-10 xl:hidden">
        <div class="flex justify-end pb-3">
            <x-forms.dropdown :id="'section-nav-menu-page'" align="end" width="w-[220px]"
                trigger-class="h-8! gap-1.5! rounded-full! px-3! text-xs! font-medium! shadow-[0_2px_8px_rgba(16,24,40,.1)] [&_svg]:size-icon-xs! [&_svg]:text-faint">
                <x-slot:trigger>
                    <x-heroicon-o-bars-3-bottom-left />
                    <span data-current-section>Nesta página</span>
                </x-slot:trigger>

                @foreach ($sections as $section)
                    <x-forms.dropdown-item href="#{{ $section['id'] }}" data-section-link="{{ $section['id'] }}" data-active="false"
                        class="data-[active=true]:bg-accent-soft data-[active=true]:text-ink">
                        {{ $section['label'] }}
                    </x-forms.dropdown-item>
                @endforeach
            </x-forms.dropdown>
        </div>
    </div>
@endif
