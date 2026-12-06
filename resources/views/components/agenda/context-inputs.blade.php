@props(['context'])

{{-- Which screen this form answers to (`App\Support\Agenda\EntryContext`):
     the action comes back as that screen's slot. --}}
@foreach ($context->toQuery()['context'] as $key => $value)
    <input type="hidden" name="context[{{ $key }}]" value="{{ $value }}">
@endforeach
