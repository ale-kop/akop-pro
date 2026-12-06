@props([
    'name' => 'avatar',
    'src' => null,
    'initials' => '?',
    'hint' => null,
    // Set both to decouple the avatar from any other field in the enclosing
    // form: picking or removing a photo submits `autoSubmitForm` right away,
    // through a hidden [data-ak-ajax] element `ajax-post.js`'s delegated
    // submit listener finds by the form's id — the same pattern
    // the organization logo uses, so an in-progress edit
    // elsewhere in a bigger form is never swept up by the avatar's own save.
    'autoSubmitForm' => null,
    'autoSubmitAction' => null,
])

{{--
    Avatar picker: circular preview + file input, centered.

    Opening the picker from the circle is the <label> wrapping the input — native
    behavior, no JS and no id shared between elements. The `avatar` module only
    handles the preview (FileReader), the remove button and (when
    `autoSubmitForm` is set) submitting the enclosing form right away; it
    finds its parts by data-ak-* inside the nearest [data-ak-avatar], so
    several can live on the same page without coordinating anything.

    Having an image or not is a data-attribute on the container
    (`data-has-image`), and what reacts are the `group-data-[…]/av:` variants —
    no classList.toggle anywhere.
--}}
<div {{ $attributes->class('group/av relative flex flex-col items-center gap-2 text-center') }}
    data-ak-avatar data-has-image="{{ $src ? 'true' : 'false' }}">

    @if ($autoSubmitForm)
        <span class="hidden" data-ak-ajax="{{ $autoSubmitForm }}" data-ak-action="{{ $autoSubmitAction }}"></span>
    @endif

    {{-- The circle and its two overlaid controls share this box. `relative` on
         a wrapper rather than on the <label> itself: the remove button cannot
         live inside the label — a click on it would reach the file input and
         open the picker, which is the opposite of removing. --}}
    <div class="relative">
        <label class="group/pic relative flex h-24 w-24 cursor-pointer items-center justify-center overflow-hidden rounded-full bg-accent-soft transition-shadow duration-150 focus-within:shadow-focus">
            <input type="file" name="{{ $name }}" accept="image/png,image/jpeg,image/webp"
                class="sr-only" data-ak-avatar-input @if ($autoSubmitForm) data-ak-auto-submit @endif>

            <span class="font-display text-2xl font-bold text-accent group-data-[has-image=true]/av:hidden">{{ $initials }}</span>

            <img src="{{ $src }}" alt="" data-ak-avatar-preview
                class="absolute inset-0 hidden h-full w-full object-cover group-data-[has-image=true]/av:block">

            <span class="absolute inset-0 flex flex-col items-center justify-center gap-1 bg-ink/55 text-white opacity-0 transition-opacity duration-150 group-hover/pic:opacity-100 group-focus-within/pic:opacity-100 [&_svg]:size-icon">
                <x-heroicon-o-camera />
                <span class="text-xs font-medium leading-none group-data-[has-image=true]/av:hidden">Adicione sua foto</span>
                <span class="hidden text-xs font-medium leading-none group-data-[has-image=true]/av:inline">Alterar foto</span>
            </span>
        </label>

        {{-- Only meaningful when there is an image, and only in the way: a
             standing "Remover foto" under every avatar reads as an instruction.
             `hidden`/`flex` answers "is there a photo?" and the opacity answers
             "is the pointer here?" — two independent axes, so neither variant
             has to be chained onto the other. --}}
        {{-- `!` on the three that fight the button's own base: h-control,
             w-control and rounded-button are unvariant utilities of the same
             family as mine, so which one wins would come down to their order in
             the generated sheet. The display pair needs none — Tailwind always
             orders a variant after its plain counterpart, which is what makes
             `hidden` + `group-data-[…]:flex` reliable (the same pair the
             initials and the preview already rely on). --}}
        <x-forms.button type="button" variant="icon" data-ak-avatar-clear aria-label="Remover foto"
            class="absolute -left-1 -top-1 hidden h-8! w-8! rounded-full! opacity-0 transition-opacity duration-150 hover:text-bad! group-hover/av:opacity-100 group-focus-within/av:opacity-100 group-data-[has-image=true]/av:flex">
            <x-heroicon-o-trash />
        </x-forms.button>
    </div>

    @if ($hint)
        {{-- Absolute, so appearing costs no reflow — the name beside (or below)
             the circle must not jump when the pointer crosses it. It is a
             specification of what the picker accepts, and it is worth reading
             exactly when somebody is about to pick something. --}}
        <div class="pointer-events-none absolute left-1/2 top-full z-10 mt-1.5 w-52 -translate-x-1/2 rounded-field border border-line bg-surface px-2.5 py-1.5 text-center opacity-0 shadow-[0_8px_24px_rgba(16,24,40,.12)] transition-opacity duration-150 group-hover/av:opacity-100 group-focus-within/av:opacity-100">
            <x-forms.hint>{{ $hint }}</x-forms.hint>
        </div>
    @endif

    {{-- Signals to the controller that the current image should go. --}}
    <input type="hidden" name="remove_{{ $name }}" value="" data-ak-avatar-remove-flag>
</div>
