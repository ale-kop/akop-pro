@props([
    // Required: the trigger points at the panel by it (`popovertarget`).
    'id',
    'label' => null,
    // Which edge of the trigger the panel lines up with.
    'align' => 'start',
    'width' => 'w-56',
    'variant' => 'ghost',
    // The chevron after the trigger's content; a `trigger` slot that draws its
    // own glyphs turns it off.
    'chevron' => true,
    // Extra classes for the trigger only — `$attributes` go on the wrapper.
    'triggerClass' => '',
])

{{--
    A button that opens a menu of x-forms.dropdown-item rows.

    The panel is a native `popover`, drawn in the browser's top layer: it is not
    clipped by an ancestor's `overflow-hidden` (the breadcrumb row has one) and
    the browser closes it on an outside click or Escape. What the top layer does
    not do is place it — header.js puts it under the trigger, from `data-align`.

    The trigger's text is `label`, or the `trigger` slot for something richer.
    The wrapper is `inline-flex` and carries `$attributes`, so a parent can use
    `group-has-[:popover-open]:` to keep a hover-revealed trigger visible while
    its menu is open.
--}}
<span {{ $attributes->class('inline-flex') }}>
    <x-forms.button type="button" :variant="$variant" :popovertarget="$id" aria-haspopup="menu"
        class="{{ $triggerClass }}">
        {{ $trigger ?? $label }}
        @if ($chevron)
            <x-heroicon-o-chevron-down class="size-icon-xs!" />
        @endif
    </x-forms.button>

    <div id="{{ $id }}" popover role="menu" data-ak-dropdown data-align="{{ $align }}"
        class="fixed inset-auto m-0 {{ $width }} rounded-card border border-line-2 bg-surface p-1.5 shadow-[0_14px_38px_rgba(16,24,40,.13)]">
        {{ $slot }}
    </div>
</span>
