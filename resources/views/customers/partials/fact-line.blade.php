@php
    // Every contact field shows up whether or not it is filled: this is the
    // one place in the app where a customer's registration data can be
    // corrected, and a field that hides when empty is a field nobody can fill.
    // `source` is the exception — the webhook writes it, nobody types it.
    $facts = [
        // First because it is the one fact here that is about the person
        // rather than a way to reach them — who this is at the company,
        // which is what distinguishes two contacts at the same one.
        ['label' => 'Cargo', 'name' => 'job_title', 'value' => $customer->job_title, 'type' => 'text'],
        // The one fact here that is a *record* and not a string, so it is the
        // one that is chosen rather than typed — see the picker.
        ['label' => 'Empresa', 'name' => 'company', 'value' => $customer->company?->name, 'type' => 'picker'],
        ['label' => 'WhatsApp', 'name' => 'whatsapp_number', 'value' => $customer->whatsapp_number, 'type' => 'text', 'mask' => 'whatsapp'],
        ['label' => 'Telefone', 'name' => 'phone', 'value' => $customer->phone, 'type' => 'text', 'mask' => 'phone'],
        ['label' => 'E-mail', 'name' => 'email', 'value' => $customer->email, 'type' => 'email'],
        ['label' => 'LinkedIn', 'name' => 'linkedin_url', 'value' => $customer->linkedin_url, 'type' => 'text'],
    ];
@endphp

{{-- A filled fact reads "Label value"; an empty one is just "+ label", in the
     field's own placeholder, so the line is not six labels with half of them
     saying "Adicionar". The field is still there to click — that is the
     whole reason every one is drawn. --}}
<div id="{{ $slotId }}" class="mt-4 flex flex-wrap items-center gap-x-5 gap-y-1.5 text-sm text-muted">
    @foreach ($facts as $fact)
        <div class="flex items-center gap-1.5">
            @if (filled($fact['value']))
                {{ $fact['label'] }}
            @endif

            @if ($fact['type'] === 'picker')
                {{-- Deliberately not an `x-forms.inline-edit`, and deliberately
                     not an `x-forms.button` either. It is neither: the value it
                     shows belongs to a row somebody chooses from a list, so it
                     cannot be typed over — and it sits in a line of values, so
                     a control with an edge would be the only boxed thing in it.
                     What it borrows from the inline edit is the house idiom for
                     "this is editable", the hover tint; what it adds is
                     `cursor-pointer`, because this one opens something instead
                     of putting a caret where the text is.

                     A real <button> rather than a span with a role: the modal
                     opens on `click`, which a span does not fire on Enter — the
                     same shape the header's "Minha conta" trigger uses. --}}
                <button type="button"
                    data-ak-modal-open="main-modal"
                    data-ak-modal-url="{{ route('customers.company.edit', $customer) }}"
                    aria-label="{{ $fact['value'] ? 'Trocar a empresa' : 'Vincular a uma empresa' }}"
                    class="-mx-1.5 cursor-pointer rounded-[6px] px-1.5 py-0.5 font-medium transition-colors hover:bg-accent-soft {{ blank($fact['value']) ? 'text-faint' : 'text-ink' }}">
                    {{ $fact['value'] ?: '+ '.mb_strtolower($fact['label']) }}
                </button>
            @else
                <x-forms.inline-edit
                    :name="$fact['name']"
                    :type="$fact['type']"
                    :value="$fact['value']"
                    :action="route('customers.update', $customer)"
                    :form-id="'customer-'.$customer->id.'-'.$fact['name'].'-form'"
                    :aria-label="'Editar '.$fact['label']"
                    :placeholder="'+ '.($fact['label'] === 'LinkedIn' ? $fact['label'] : mb_strtolower($fact['label']))"
                    :mask="$fact['mask'] ?? null"
                    class="font-medium text-ink"
                />
            @endif
        </div>
    @endforeach

    @if ($customer->source)
        <div>Origem <b class="font-medium text-ink">{{ $customer->source->label() }}</b></div>
    @endif
</div>
