@props([
    'icon' => null,
    // A link.
    'href' => null,
    // Opens a control by id — the upload input of a dropzone, say.
    'for' => null,
    // An AJAX action: the row becomes a form that PATCHes (or `method`) `action`
    // with `fields`, answered the way every data-ak-ajax request is (toast,
    // updatableSlots). The form is the row's own, so a menu can hold several.
    'action' => null,
    'method' => 'PATCH',
    'fields' => [],
    'disabled' => false,
])

@php($formId = $action ? 'dd-'.\Illuminate\Support\Str::random(8) : null)

{{--
    One row of an x-forms.dropdown: a link, a label for a file input, or an AJAX
    action. All three are x-forms.button variant="menu", so they look and
    disable alike. The action's button stays a submit (never `type="button"`
    next to data-ak-ajax — Enter would die, see AGENTS.md).
--}}
@if ($action)
    <form id="{{ $formId }}">
        @csrf
        @method($method)
        @foreach ($fields as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <x-forms.button variant="menu" :disabled="$disabled" {{ $attributes }}
            data-ak-ajax="{{ $formId }}" data-ak-action="{{ $action }}">
            @if ($icon)<x-dynamic-component :component="'heroicon-o-'.$icon" />@endif{{ $slot }}
        </x-forms.button>
    </form>
@else
    <x-forms.button variant="menu" :href="$href" :for="$for" :disabled="$disabled" {{ $attributes }}>
        @if ($icon)<x-dynamic-component :component="'heroicon-o-'.$icon" />@endif{{ $slot }}
    </x-forms.button>
@endif
