{{-- Field with an attached action (input + button). Put one control and one <x-forms.button> inside. --}}
<div {{ $attributes->class('flex [&>:first-child]:flex-1 [&>:first-child]:rounded-r-none [&>:first-child]:border-r-0 [&>:last-child]:rounded-l-none') }}>
    {{ $slot }}
</div>
