@props([
    // Said by the title on hover and to a screen reader.
    'label',
    'selected' => false,
])

{{--
    A colour chip that can be picked: the account menu's background (wash)
    and an agenda column's colour. The colour is the caller's — a `style`
    background or a `bg-*` class — and so is the hook its script reads
    (`data-wash`, `data-ak-lane-color`). The script marks the pick with
    `data-selected`, which draws the ring and the check.

    A raw <button> and not `x-forms.button`: a 26px square with no label has
    none of that component's padding, height or spinner to keep.
--}}
<button type="button" data-selected="{{ $selected ? 'true' : 'false' }}" title="{{ $label }}" aria-label="{{ $label }}"
    {{ $attributes->class('relative h-[26px] w-[26px] shrink-0 rounded-lg border border-[rgba(26,26,46,.08)] transition-transform duration-150 ease-[cubic-bezier(.32,.72,0,1)] hover:-translate-y-px data-[selected=true]:shadow-[0_0_0_2px_var(--color-surface),0_0_0_3.5px_var(--color-accent)] [&_svg]:absolute [&_svg]:inset-0 [&_svg]:m-auto [&_svg]:size-icon-xs [&_svg]:scale-[.6] [&_svg]:text-ink [&_svg]:opacity-0 [&_svg]:transition-all [&_svg]:duration-150 data-[selected=true]:[&_svg]:scale-100 data-[selected=true]:[&_svg]:opacity-100') }}>
    <x-heroicon-o-check />
</button>
