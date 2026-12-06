{{--
    The heading of a section on a content-heavy page.

    The house style is a marker-pen underline, never a filled label: the title
    carries no background of its own. The single moment it gets one is when
    somebody picks it in "Nesta página" — `section-nav.js` puts
    `animate-section-flash` on the `[data-section-title]` inside the section it
    just scrolled to, and that flash is what confirms where the click landed. A
    heading painted all the time has nothing left to say at that moment.

    It lives in a component because the two things have to agree: the class list
    here and the `[data-section-title]` hook the JS looks for. Copied by hand
    into a new page, one of them eventually drifts — and a heading that simply
    never flashes is invisible as a bug.
--}}
<div data-section-title
    {{ $attributes->class('mb-1 inline-block border-b-3 border-b-bad-line/90 px-0.5 font-display text-lg font-bold leading-4 text-ink') }}>
    {{ $slot }}
</div>
