{{--
    The two answers to the history question — whether a newly connected
    number brings the conversations already on the handset.

    Used by the WhatsApp setup flow (opened from the card on the home), where
    checking one saves at once (`whatsapp-signup.js` listens inside
    [data-ak-wa-history-choices], passed in as an attribute), and by
    `/organization`, where it sits in a form with a Salvar of its own.
    Unchecked on both until a decision is on record: "never asked" and "chose
    not to import" store the same `false`, and pre-checking one would read as a
    choice nobody made.
--}}
@props(['organization'])

@php
    $decided = $organization->hasDecidedAboutHistoryImport();
@endphp

<div {{ $attributes->class('grid gap-2 sm:grid-cols-2') }}>
    <x-forms.radio id="whatsapp-history-no" name="import_whatsapp_history" value="0"
        :checked="$decided && ! $organization->import_whatsapp_history"
        label="Não importar" description="A timeline começa agora. Só entra o que chegar daqui em diante." />

    <x-forms.radio id="whatsapp-history-yes" name="import_whatsapp_history" value="1"
        :checked="$decided && $organization->import_whatsapp_history"
        label="Importar o histórico" description="Traz as conversas anteriores do aparelho, com a responsabilidade de LGPD sobre esse dado." />
</div>
