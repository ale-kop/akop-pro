@props([
    'name' => null,
    'value' => '',
    'type' => 'text',
    'action' => null,
    'formId' => null,
    'placeholder' => 'Adicionar',
    'ariaLabel' => null,
    // A mask.js preset — `phone`, `whatsapp`, `cnpj`… The value is stored as
    // the server keeps it and shown, in both the text and the input, the way
    // the mask writes it.
    'mask' => null,
    // The verb the form sends. PATCH by default; a resource whose PATCH is
    // already another act (an agenda entry's is "concluir") passes PUT.
    'method' => 'PATCH',
    // What the field shows when it is not the value itself — a date stored as
    // 2026-09-04 and read as "Sexta-feira, 04/09". The server answers a save with
    // `inlineDisplay` to keep the two in step.
    'display' => null,
    // A textarea that grows with its text: Enter is a new line, so it saves on
    // leaving the field or on Ctrl/⌘+Enter. Block-level, the width of where it is.
    'multiline' => false,
])

{{--
    Inline-editable text: a plain span until clicked, then the same text on a
    tinted fill with an accent rule under it — no input box, no size of its own.

    **It never changes size, and that is the whole design.** The editor used to
    be an `x-forms.input`: 40px tall, `w-64` wide, `text-sm`, with two 38px icon
    buttons beside it. Against a 25px display heading it came out *smaller* than
    the text it replaced; against a phone number in the fact row it was 344×40
    where the value was 108×21, so clicking a field shoved the whole row down a
    line. The input here inherits its typography from wherever the component is
    used (see `[data-ak-inline-edit-input]` in app.css) and is sized to its text
    by a mirror span, so the edit state is the display state plus a background.

    `cursor-text` plus `hover:bg-accent-soft` is the house idiom for "this text
    is editable" — reuse the same two utilities anywhere else a value should
    read this way. Edit mode therefore cannot be *only* a tint: it would be the
    hover state, and hovering would look like editing. The accent rule under the
    text is what separates them, and it is also the focus indicator.

    **There is no confirm button.** Enter or leaving the field saves; Escape or
    the × reverts. Saving goes through the same `data-ak-ajax` flow as every
    other form in the app, via a hidden submit button — which is a real submit
    button, not `type="button"`, so a form with no JS still answers Enter.

    An empty value shows `placeholder` instead — a span with nothing in it has
    no width, and a field nobody can click is a field nobody can fill. Which is
    why the real value travels in `data-value` and not in the text: they are
    the same string only while the field is filled.

    `multiline` swaps the input for a textarea that grows with its text, for a
    paragraph (an agenda entry's details); `display` is the text a value reads
    as when the two differ, a date being the case (the agenda entry's day).

    A rejected save comes back into edit mode with the typed text still there
    and the server's own message under the field ("O campo e-mail deve ser um
    endereço de e-mail válido"), not a modal — see inline-edit.js.
--}}
<div {{ $attributes->class(['group/ie relative max-w-full', 'inline-block align-baseline' => ! $multiline, 'block' => $multiline]) }}
    data-ak-inline-edit data-mode="display"
    data-placeholder="{{ $placeholder }}"
    data-empty="{{ blank($value) ? 'true' : 'false' }}">

    <form id="{{ $formId }}">
        @csrf
        @method($method)
        {{-- Hidden inputs the save carries besides the value — which screen
             to redraw, say (`x-agenda.context-inputs`). --}}
        {{ $slot }}

        <span @class([
                '-mx-1.5 cursor-text rounded-[6px] px-1.5 py-0.5 transition-colors hover:bg-accent-soft group-data-[mode=edit]/ie:hidden group-data-[empty=true]/ie:text-faint',
                'block whitespace-pre-line' => $multiline,
            ])
            role="button" tabindex="0" aria-label="{{ $ariaLabel ?? 'Editar' }}"
            data-value="{{ $value }}"
            data-ak-inline-edit-display>{{ blank($value) ? $placeholder : ($display ?? $value) }}</span>

        {{-- The rule is `inset` rather than a border so it costs no layout: a
             border would add a pixel of height and nudge the baseline every
             time somebody clicks a value. --}}
        <span @class([
                '-mx-1.5 hidden max-w-full gap-0.5 rounded-b-[2px]',
                'items-center group-data-[mode=edit]/ie:inline-flex' => ! $multiline,
                'items-start group-data-[mode=edit]/ie:flex' => $multiline,
                'rounded-t-[6px] bg-accent-soft px-1.5 py-0.5 shadow-[inset_0_-2px_0_0_var(--color-accent)] group-data-[error=true]/ie:bg-bad-soft group-data-[error=true]/ie:shadow-[inset_0_-2px_0_0_var(--color-bad)]',
            ])
            data-ak-inline-edit-editor>
            {{-- Everything expressible as a utility is one; only `font: inherit`
                 lives in app.css, because Tailwind has no utility for it. The
                 focus reset is deliberate: `:focus-visible` paints
                 `--shadow-focus` on everything by default, which is right for a
                 control with an edge and wrong here — the input is focused for
                 as long as edit mode lasts, so the glow would be exactly the
                 box this component removes. The fill and the rule under the
                 text are the focus state. --}}
            @if ($multiline)
                {{-- Its height follows its text (inline-edit.js), so the
                     paragraph and its editor are the same size. --}}
                <textarea name="{{ $name }}" rows="1"
                    aria-label="{{ $ariaLabel ?? 'Editar' }}"
                    class="m-0 block min-w-0 flex-1 resize-none overflow-hidden border-0 bg-transparent p-0 text-inherit focus:shadow-none focus:outline-none"
                    data-ak-inline-edit-input>{{ $value }}</textarea>
            @else
                <input type="{{ $type }}" name="{{ $name }}" value="{{ $value }}"
                    aria-label="{{ $ariaLabel ?? 'Editar' }}"
                    class="m-0 min-w-[2ch] max-w-full border-0 bg-transparent p-0 text-inherit focus:shadow-none focus:outline-none"
                    data-ak-inline-edit-input @if ($mask) data-ak-mask="{{ $mask }}" @endif />
            @endif

            {{-- Sized in `em`, so it is a small × next to a phone number and a
                 larger one next to a heading, without either being told about
                 the other. `type="button"` is safe here and only here: the rule
                 in AGENTS.md is about a button carrying `data-ak-ajax`, and
                 this one carries none — the hidden submit below is what saves. --}}
            <button type="button" data-ak-inline-edit-cancel aria-label="Cancelar"
                class="ml-[.15em] inline-flex h-[1.05em] w-[1.05em] flex-none cursor-pointer items-center justify-center rounded-[4px] text-accent-ink opacity-55 transition group-data-[error=true]/ie:text-bad-ink hover:bg-accent-line hover:opacity-100">
                <x-heroicon-o-x-mark class="h-[.7em] w-[.7em]" stroke-width="2.4" />
            </button>
        </span>

        {{-- What actually saves. Hidden, never focusable, and a *submit* button
             on purpose: a form whose only ajax control is `type="button"` stops
             answering Enter, silently (AGENTS.md). --}}
        <button class="hidden" tabindex="-1" aria-hidden="true"
            data-ak-ajax="{{ $formId }}" data-ak-action="{{ $action }}"
            data-ak-inline-edit-submit></button>
    </form>

    {{-- Absolutely positioned so a rejected value never reflows the row it sits
         in — the fact line wraps four of these, and a message that pushed its
         neighbours around would move the field out from under the cursor. --}}
    <span class="pointer-events-none absolute left-0 top-full z-10 mt-1 hidden max-w-[min(20rem,80vw)] rounded-field bg-bad-soft px-2 py-1 text-xs font-normal leading-snug text-bad-ink shadow-sm group-data-[error=true]/ie:block"
        role="alert" data-ak-inline-edit-error></span>
</div>
