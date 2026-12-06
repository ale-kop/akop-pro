@props([
    'label' => null,
    'for' => null,
    'hint' => null,
    'error' => null,
])

<div {{ $attributes->class('field') }}>
    @if ($label)
        <x-forms.label :for="$for">{{ $label }}</x-forms.label>
    @endif

    {{ $slot }}

    @if ($error)
        <x-forms.hint variant="error">{{ $error }}</x-forms.hint>
    @elseif ($hint)
        <x-forms.hint>{{ $hint }}</x-forms.hint>
    @endif
</div>
