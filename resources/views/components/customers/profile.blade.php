@props(['customer'])

{{--
    A customer, as the side panel shows them — the only place a customer is
    shown. `/customers/{id}` is the customer list with this panel already open
    (layout's `panel` slot); everywhere else `customers.panel` sends it into
    the panel over the screen it was opened from (x-customers.link).

    The panel is 3/4 of the screen from `md` and all of it on a phone, so what
    decides the layout is the panel's own width, not the viewport's: container
    queries against the panel (`@container/panel` is on `[data-panel-content]`,
    in side-panel.js and in the layout). Wide enough (`@4xl/panel`), "Nesta
    página" is the rail on the right and the content takes the rest; narrower,
    it is the pill in the header, beside the link and the ×.

    `data-panel-scroll` is the panel's scroll container: side-panel.js focuses
    it, so the keyboard scrolls the customer, and section-nav.js follows it.
--}}
@php
    // A colleague thread has the agenda and the activity and nothing else: it
    // is a conversation with a teammate, and the panels below treat the record
    // as somebody being sold to (CustomerPolicy::sell refuses their routes).
    $thread = $customer->isColleagueThread();

    $openDeals = $thread ? null : \App\Support\Customers\OpenDeals::for($customer)->label();

    // Six, and the order is the order somebody asks the questions in: what do
    // I do, what stood out, who is this, what is open, what did I promise,
    // what happened.
    //
    // "Quem é" is the conversation read — the one account of the person,
    // written on its own after each conversation. It used to sit behind a
    // disclosure while an on-demand briefing held this slot; the briefing
    // existed for 4 of 100 customers and is gone
    // (docs-and-specs/customer-ficha-phase-2.md).
    $sections = array_values(array_filter([
        $thread ? null : ['id' => 'customer-recommendation-slot', 'label' => 'O que fazer'],
        $thread ? null : ['id' => 'customer-highlights-slot', 'label' => 'Destaques'],
        $thread ? null : ['id' => \App\View\Components\Customers\ConversationInsight::SLOT_ID, 'label' => 'Quem é'],
        $thread ? null : ['id' => 'customer-contexts-slot', 'label' => 'Negócios'],
        ['id' => 'customer-agenda-slot', 'label' => 'Agenda'],
        ['id' => 'customer-activity', 'label' => 'Atividade'],
    ]));
@endphp

{{-- `data-ak-identity` (customer-identity.js): "Cliente" turns into the
     customer's photo and name once the name below has scrolled away, and the
     name drops the rest of the registration data down over the content.
     Relative because those details are positioned against the header. --}}
<x-dialog-header closes="panel" data-ak-identity data-stuck="false" data-open="false" class="group/identity relative z-10 bg-surface">
    <x-slot:lead>
        <x-customers.identity-bar :customer="$customer" />
    </x-slot:lead>

    <x-slot:actions>
        {{-- "Nesta página" while the rail does not fit: up here it is never
             scrolled away and never sits over the content. The link and the
             WhatsApp chat are beside the name below (x-customers.contact-
             actions), which leaves the width here to the name. --}}
        <x-customers.section-nav-mobile :sections="$sections" in="panel" />
    </x-slot:actions>
</x-dialog-header>

{{-- Scroll container › the two columns › the content. Left unindented below,
     so the content reads at the depth it had on the page it came from.

     No `max-w` and no `mx-auto` on the columns (owner, 2026-11-11): on a wide
     panel the cap centred them and left a blank band on the left. The rail
     keeps its width on the right and the content takes every pixel left of
     it, so a wider panel grows the content leftward. --}}
<div data-panel-scroll tabindex="-1" class="min-h-0 flex-1 overflow-y-auto scroll-smooth px-5 pb-16 pt-6 focus:outline-none focus-visible:shadow-none motion-reduce:scroll-auto sm:px-8">
<div class="@4xl/panel:grid @4xl/panel:grid-cols-[minmax(0,1fr)_12.5rem] @4xl/panel:gap-10">
<div class="min-w-0">
    {{-- `data-identity-anchor`: once this row has scrolled out of the panel,
         the name moves up into the header. --}}
    <div data-identity-anchor class="flex items-center gap-3.5">
        <x-avatar :src="$customer->avatarUrl()" :initials="$customer->initials()" class="h-14 w-14 shrink-0 text-lg" />

        <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1">
                {{-- A rename shows here at once; the list under the panel
                     on /customers redraws itself when the panel closes
                     (customer-palette.js). --}}
                @if ($thread)
                    {{-- The colleague's own name, kept in step with their
                         profile — not editable here. --}}
                    <div class="font-display text-2xl font-semibold leading-[1.15] tracking-[-0.02em] text-ink">{{ $customer->name }}</div>
                    <x-customers.colleague-badge />
                @else
                    <x-forms.inline-edit
                        name="name"
                        :value="$customer->name"
                        :action="route('customers.update', $customer)"
                        :form-id="'customer-'.$customer->id.'-name-form'"
                        aria-label="Editar nome"
                        placeholder="Sem nome"
                        class="font-display text-2xl font-semibold leading-[1.15] tracking-[-0.02em] text-ink"
                    />
                @endif
            </div>
            {{-- The company used to sit here too. It moved into the fact line
                 below, where it is editable — shown in both places, an inline
                 rename would update one and leave this one saying the old name
                 until a reload. --}}
            <div class="mt-1 text-sm text-muted">
                @if ($thread)
                    Conversa com um colega da equipe. Só você vê.
                @else
                    {{ $customer->assignedTo?->name }}
                @endif
            </div>
            {{-- The anchor line: what is open, straight out of `deals`. It
                 replaces the stage pill that used to sit beside the name —
                 that showed `latestOpenDeal`'s stage, so with two deals open it
                 named one of them with nothing saying which. This says "3
                 negócios em aberto" and the panel below says which three. --}}
            @if ($openDeals)
                <div class="mt-0.5 text-sm text-muted">{{ $openDeals }}</div>
            @endif
        </div>

        <x-customers.contact-actions :customer="$customer" />
    </div>

    @unless ($thread)
        <x-customers.fact-line :customer="$customer" />
    @endunless

    <div class="mt-6 flex flex-col gap-12 border-t border-line pt-8">
        @if ($customer->notes)
            <div>
                <p class="text-sm leading-relaxed text-body">{{ $customer->notes }}</p>
            </div>
        @endif

        @unless ($thread)
            <x-customers.recommendation :customer="$customer" />
            <x-customers.highlights :customer="$customer" />
            <x-customers.conversation-insight :customer="$customer" />
            <x-customers.deals :customer="$customer" />
        @endunless
        <x-customers.agenda :customer="$customer" />

        <div id="customer-activity" class="scroll-mt-1">
            <x-section-title>Atividade</x-section-title>
            <div class="mt-0.5 text-xs text-muted">
                Mensagens, notas e chamadas — da mais recente para a mais antiga.
                {{-- The words of a WhatsApp message are its line owner's
                     (Interaction::textVisibleTo()); this is the one way they
                     let somebody else read some. --}}
                @can('share', $customer)
                    <x-forms.button type="button" variant="link" class="text-xs!"
                        data-ak-modal-open="main-modal"
                        data-ak-modal-url="{{ route('customers.shares.create', $customer) }}">
                        Compartilhar conversa
                    </x-forms.button>
                @endcan
            </div>

            <div class="mt-4">
                <x-customers.timeline :customer="$customer" />
            </div>
        </div>
    </div>
</div>

<aside class="hidden @4xl/panel:block">
    <x-customers.section-nav-desktop :sections="$sections" />
</aside>
</div>
</div>
