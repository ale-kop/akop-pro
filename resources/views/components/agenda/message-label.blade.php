{{--
    The answer to an act on this entry ("Tarefa concluída."), said on the
    entry (`App\View\Components\Agenda\MessageLabel`). Empty and hidden until
    `message-label.js` fills it with the response's `message` and the toast's
    tone; it fades on its own. Absolutely placed — where is the caller's
    `class` — so showing it moves nothing around it.
--}}
<span
    {{ $attributes->class('pointer-events-none absolute z-20 hidden max-w-[calc(100%-1rem)] items-center truncate whitespace-nowrap rounded-full border px-2 py-0.5 text-xs font-semibold leading-tight shadow-xs transition-opacity duration-500 data-[shown=true]:inline-flex data-[leaving=true]:opacity-0 motion-safe:data-[shown=true]:animate-label-in') }}
    data-ak-message-label="{{ $labelKey }}"
    role="status"
></span>
