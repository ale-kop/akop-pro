{{-- The organization's mark, at the left of the bar above the home page: a
     square tile with its two initials until a logo is uploaded, the logo
     itself afterwards (square, or wider than tall — the height is fixed and the
     width follows), and the name beside it. Which of the two are drawn is the
     organization's choice, made here by an administrator and seen by everybody.

     Administrators get two hover affordances: the mark itself reveals the
     upload, and an "Opções" button appears beside the brand with the rest
     (swap the logo, go back to the initials, hide the name or the mark). A slot
     (not `reload`) so any of it only ever needs a toast.

     The menu is x-forms.dropdown, whose panel is a native `popover`: the bar
     clips what overflows it, and the top layer is outside that clipping. --}}
@php
    $hasLogo = (bool) $organization->avatarUrl();
    $showName = $organization->showsBrandName();
    $showMark = $organization->showsBrandMark();
    $markWord = $hasLogo ? 'logo' : 'ícone';
    $uploadLabel = $hasLogo ? 'Trocar logo' : 'Enviar logo';
    // Hiding the last thing that is still drawn would leave a bar with
    // nothing to hover; the request refuses it too.
    $cantHideName = $showName && ! $showMark;
    $cantHideMark = $showMark && ! $showName;
@endphp
<div id="{{ $slotId }}" class="group/orglogo relative flex items-center gap-2.5">
    @if ($canEdit)
        {{-- Not on the file input itself: clicking a <label> synthesizes a
             click on the input to open the picker, and that click also
             bubbles — ajax-post.js's delegated click listener would intercept
             it and submit before any file is chosen. This hidden element is
             what the submit listener (fired by auto-submit.js after a file is
             actually picked) finds via form.querySelector('[data-ak-ajax]');
             being a sibling rather than an ancestor of the input, it is
             invisible to closest() on the click path. The labels that open the
             picker sit outside the form and point at the input with `for`. --}}
        <form id="org-logo-form" class="contents">
            @csrf
            @method('PATCH')
            <span class="hidden" data-ak-ajax="org-logo-form" data-ak-action="{{ route('organization.update') }}"></span>
            <input type="file" id="org-logo-input" name="avatar" accept="image/png,image/jpeg,image/webp" class="sr-only" tabindex="-1" data-ak-auto-submit>
        </form>
    @endif

    @if ($showMark)
        <div class="relative shrink-0">
            @if ($hasLogo)
                <img src="{{ $organization->avatarUrl() }}" alt="{{ $organization->name }}"
                    class="block h-9 w-auto max-w-40 rounded-field object-contain max-[680px]:max-w-24">
            @else
                <span class="flex size-9 items-center justify-center rounded-field bg-accent-soft font-display text-sm font-bold tracking-[0.02em] text-accent" aria-hidden="true">
                    {{ $organization->initials() }}
                </span>
            @endif

            @if ($canEdit)
                <label for="org-logo-input" title="{{ $uploadLabel }}"
                    class="absolute inset-0 flex cursor-pointer items-center justify-center rounded-field bg-ink/60 text-white opacity-0 transition-opacity duration-150 hover:opacity-100">
                    <x-heroicon-o-arrow-up-tray class="size-icon" />
                    <span class="sr-only">{{ $uploadLabel }}</span>
                </label>
            @endif
        </div>
    @endif

    @if ($showName)
        <span class="truncate font-display text-base font-semibold tracking-[-0.01em] text-ink max-[680px]:max-w-[34vw]">{{ $organization->name }}</span>
    @endif

    @if ($canEdit)
        {{-- Out of the flow, beside the brand: an invisible button that took
             room would pull the centred logo and name off the centre. --}}
        {{-- On a narrow or touch screen there is no hover to reveal it, so it
             stays visible and shrinks to the dots; the name and logo are capped
             above so it never leaves the bar. --}}
        <x-forms.dropdown id="org-brand-menu" :chevron="false" class="absolute left-full top-1/2 ml-2.5 -translate-y-1/2"
            trigger-class="h-8! px-2.5! text-xs! opacity-0 transition-opacity duration-150 focus:opacity-100 group-hover/orglogo:opacity-100 group-has-[:popover-open]/orglogo:opacity-100 max-[680px]:opacity-100 [@media(hover:none)]:opacity-100">
            <x-slot:trigger>
                <span class="max-[680px]:sr-only">Opções</span>
                <x-heroicon-o-chevron-down class="size-icon-xs! max-[680px]:hidden" />
                <x-heroicon-o-ellipsis-horizontal class="hidden size-icon! max-[680px]:block" />
            </x-slot:trigger>

            <x-forms.dropdown-item for="org-logo-input" icon="arrow-up-tray">{{ $uploadLabel }}</x-forms.dropdown-item>

            @if ($hasLogo)
                <x-forms.dropdown-item icon="identification" :action="route('organization.update')" :fields="['remove_avatar' => 1]">
                    Usar iniciais
                </x-forms.dropdown-item>
            @endif

            <div role="separator" class="my-1.5 h-px bg-line"></div>

            <x-forms.dropdown-item :icon="$showName ? 'eye-slash' : 'eye'" :action="route('organization.update')"
                :fields="['show_brand_name' => $showName ? 0 : 1]" :disabled="$cantHideName">
                {{ $showName ? 'Esconder nome' : 'Mostrar nome' }}
            </x-forms.dropdown-item>

            <x-forms.dropdown-item :icon="$showMark ? 'eye-slash' : 'eye'" :action="route('organization.update')"
                :fields="['show_brand_mark' => $showMark ? 0 : 1]" :disabled="$cantHideMark">
                {{ $showMark ? 'Esconder' : 'Mostrar' }} {{ $markWord }}
            </x-forms.dropdown-item>
        </x-forms.dropdown>
    @endif
</div>
