@props([
    'customer',
    // Drawn as an x-forms.button of this variant; a plain <a> without one.
    'variant' => null,
])

{{--
    A link to a customer, anywhere in the app. It opens the customer in the
    side panel, wide, over whatever screen it was pressed on, and puts the
    customer's address in the bar while the panel is open (`data-ak-panel-href`),
    so Back closes it and a reload or a copied link brings it back.

    The `href` is that same address, `customers.show`: a new tab, a link with no
    script, a link pasted into WhatsApp — all of them get the customer's list
    with this customer's panel already open.

    One component, because "how does a customer open" had become three
    attributes repeated by hand on every row, card and button that names one.
--}}
@php
    $address = route('customers.show', $customer);

    // Merged inline below: Blade forwards an attribute bag into a component
    // tag only when it is written as `$attributes` itself.
    $opens = [
        'data-ak-panel-open' => true,
        'data-ak-panel-url' => route('customers.panel', $customer),
        'data-ak-panel-size' => 'wide',
        'data-ak-panel-href' => $address,
    ];
@endphp

@if ($variant)
    <x-forms.button :href="$address" :variant="$variant" {{ $attributes->merge($opens) }}>{{ $slot }}</x-forms.button>
@else
    <a href="{{ $address }}" {{ $attributes->merge($opens) }}>{{ $slot }}</a>
@endif
