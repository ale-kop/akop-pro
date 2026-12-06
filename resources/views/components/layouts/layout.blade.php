@use('App\View\Components\Layouts\HeaderAvatar')
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
{{-- `wrap-break-word` because most of what the app shows was typed by
     somebody else: a customer's 300-character tracking link in a WhatsApp
     message is one word to the browser, and it pushed the page wide enough to
     scroll sideways. It inherits, and it breaks a word only when nothing else
     fits on the line. --}}
<body class="h-dvh overflow-hidden wrap-break-word antialiased">

    @php
        $user = auth()->user();
        // A single model coming from the guard: strict mode does not arm the
        // lazy-loading guard there (see CLAUDE.md), so the relation is loaded by
        // hand — x-layouts.header-avatar renders it three times, and each is a
        // fresh HeaderAvatar instance reading $user->avatarUrl() on its own;
        // without this they'd be three queries instead of a cached relation.
        $user?->loadMissing('media');

        // A page that arrives with the side panel already open (the `panel`
        // slot, below) — `/customers/{id}`.
        $panelOpen = isset($panel) && $panel->isNotEmpty();
        $nav = [
            // "Visão geral" is the signed-in person's own profile — which does
            // not exist inside a support visit. Route model binding for it runs
            // under the *entered* organization, where the agent's own row is
            // filtered out by the global scope, so the link answers 404. The
            // customer list is the overview that actually belongs to the
            // organization being supported, and is where entering already
            // lands.
            App\Support\Superadmin\SupportSession::isActive()
                ? ['label' => 'Visão geral', 'icon' => 'squares-2x2', 'href' => route('customers.index'), 'on' => request()->routeIs('customers.index')]
                : ['label' => 'Visão geral', 'icon' => 'squares-2x2', 'href' => route('profile.show', $user), 'on' => request()->routeIs('profile.show')],
            // Opens the customer palette (#customer-palette) where the person
            // is, rather than going to a list page — `palette` is the dialog's
            // content. The `href` stays for a new tab.
            ['label' => 'Clientes',    'icon' => 'users',           'href' => route('customers.index'), 'on' => request()->routeIs('customers.*'), 'palette' => route('customers.palette')],
            ['label' => 'Agenda',      'icon' => 'calendar-days',   'href' => route('calendar.index'), 'on' => request()->routeIs('calendar.*')],
            ['label' => 'Empresas',    'icon' => 'building-office', 'href' => route('companies.index'), 'on' => request()->routeIs('companies.*')],
            // The App Review evidence screen spends AKOP Pro's own credentials:
            // a support tool, like Componentes below. `EnsureSuperadmin` on the
            // route is what refuses it; organizations connect in Organização.
            ['label' => 'WhatsApp',    'icon' => 'chat-bubble-left-right', 'href' => route('whatsapp.demo.index'), 'on' => request()->routeIs('whatsapp.*'), 'when' => (bool) $user?->can('superadmin')],
            // Team and number management — only for whoever administers the organization.
            ['label' => 'Organização', 'icon' => 'cog-6-tooth',     'href' => route('organization.index'), 'on' => request()->routeIs('organization.*'), 'when' => (bool) $user?->can('viewAny', App\Models\User::class)],
            // A development tool, not a screen of the product: it renders every
            // component in every state. `EnsureSuperadmin` is what actually
            // refuses it — a hidden item is not a permission — and this keeps
            // the nav from offering everybody a link that answers 404.
            ['label' => 'Componentes', 'icon' => 'rectangle-group', 'href' => route('reference.kit'), 'on' => request()->routeIs('reference.kit'), 'when' => (bool) $user?->can('superadmin')],
        ];
        $nav = array_values(array_filter($nav, fn ($item) => $item['when'] ?? true));
        $current = collect($nav)->firstWhere('on') ?? $nav[0];

        $acctMenuItem = 'flex h-control w-full items-center gap-[11px] rounded-lg px-2.5 text-left text-sm font-medium text-body transition-colors duration-150 hover:bg-raised [&_svg]:h-4 [&_svg]:w-4 [&_svg]:text-faint';
        // Shared look + open/close animation only — every popover hangs
        // 60px below the header (the row's own height) and declares its
        // own left/right explicitly.
        //
        // Each panel is a native `popover`, the same mechanism as
        // x-forms.dropdown: the browser opens it from `popovertarget`, keeps
        // one open at a time, closes it on an outside click or Escape and
        // exposes `aria-expanded` on every trigger — header.js used to do all
        // four by hand. `fixed inset-auto m-0` undoes the browser's centring;
        // `pointer-events-auto` is needed because the panel is still a DOM
        // child of the header, which is `pointer-events-none`. The `starting:`
        // values are where the entrance animates from, and `transition-discrete`
        // keeps the panel on screen while it fades out.
        $popoverBase = 'fixed inset-auto m-0 pointer-events-auto origin-top rounded-card border border-line-2 bg-surface text-body shadow-[0_14px_38px_rgba(16,24,40,.13)] opacity-0 -translate-y-[7px] scale-[.98] transition-[opacity,translate,scale,overlay,display] transition-discrete duration-[180ms] ease-[cubic-bezier(.32,.72,0,1)] open:opacity-100 open:translate-y-0 open:scale-100 starting:open:opacity-0 starting:open:-translate-y-[7px] starting:open:scale-[.98]';
    @endphp

    {{-- The top band. Fixed, transparent, and nothing in it moves: Menu on
         the left, the brand mark in the middle, the account on
         the right, in one grid, for the life of the page.

         The brand mark used to start here and glide down into the breadcrumb
         row as the page scrolled, while the row slid up under this band —
         which is why Menu lived outside this grid, painted beneath the row.
         The row is now a fixed band of its own below this one and the page
         scrolls inside the frame under both, so nothing ever overlaps
         anything and the three groups can sit together again.

         `pointer-events-none` on the bar, with `pointer-events-auto` back on
         each control, keeps the empty parts of the band inert: z-index alone
         only orders paint, and an invisible box still captures clicks. --}}
    <header id="app-header" data-under-panel @if ($panelOpen) inert @endif class="pointer-events-none fixed inset-x-0 top-0 z-[60] bg-transparent">
        <div class="grid h-[60px] grid-cols-[1fr_auto_1fr] items-center gap-3 px-card max-[680px]:gap-2 max-[680px]:px-[14px]">
            <button id="menu-toggle-button" type="button"
                class="pointer-events-auto flex h-[34px] items-center gap-[7px] justify-self-start rounded-lg px-3 text-hdr-sm font-medium text-muted transition-colors duration-150 ease-[cubic-bezier(.32,.72,0,1)] hover:bg-[#ececf3] hover:text-body [&_svg]:size-icon"
                aria-label="Menu" aria-haspopup="true" popovertarget="header-menu">
                <x-heroicon-o-bars-3 />
                <span class="max-[480px]:hidden">Menu</span>
            </button>

            {{-- A second trigger for the same menu popover; the browser keeps
                 `aria-expanded` right on both. --}}
            <button type="button" id="brand-mark" popovertarget="header-menu" aria-haspopup="true"
                class="pointer-events-auto flex">
                {{-- Inside the 60px band: `h-16` used to overflow it by 4px. --}}
                <img src="{{ asset('img/logo-akop-pro-dark.png') }}" class="h-10">
            </button>

            <div class="flex items-center justify-self-end gap-1.5">
                <button class="pointer-events-auto ml-1 flex items-center gap-2 rounded-full py-1 pl-1 pr-2 transition-colors duration-150 ease-[cubic-bezier(.32,.72,0,1)] hover:bg-[#ececf3] max-[680px]:hidden [&_svg]:size-icon [&_svg]:text-faint" aria-label="Conta" popovertarget="account-popover">
                    <x-layouts.header-avatar :user="$user" :slot-id="HeaderAvatar::SLOT_BRAND" />
                    <x-heroicon-o-chevron-down />
                </button>
                <button class="pointer-events-auto hidden h-[34px] w-[34px] items-center justify-center max-[680px]:flex" aria-label="Conta" popovertarget="account-popover">
                    <x-layouts.header-avatar :user="$user" :slot-id="HeaderAvatar::SLOT_TRIGGER" />
                </button>
            </div>
        </div>

        {{-- menu popover: every nav destination as a tile grid, plus a
             client-side filter over the same list — there is no site search
             index to back a real one. --}}
        <div id="header-menu" popover role="menu"
            class="{{ $popoverBase }} left-4 top-[60px] w-[300px] p-3">
            <div class="grid grid-cols-3 gap-1.5" data-menu-grid>
                @foreach ($nav as $item)
                    <a href="{{ $item['href'] }}" role="menuitem" data-menu-item data-menu-label="{{ mb_strtolower($item['label']) }}"
                        @isset($item['palette']) data-ak-customer-palette-open="{{ $item['palette'] }}" aria-keyshortcuts="Meta+K Control+K" @endisset
                        @class([
                            'flex flex-col items-center gap-1.5 rounded-field px-2 py-3 text-center text-hdr-xs font-medium text-body transition-colors duration-150 hover:bg-raised [&_svg]:size-icon-lg [&_svg]:text-faint',
                            'bg-accent-soft font-semibold text-ink [&_svg]:text-accent' => $item['on'],
                        ])>
                        <x-dynamic-component :component="'heroicon-o-'.$item['icon']" />{{ $item['label'] }}
                    </a>
                @endforeach
            </div>
            <div class="mt-2.5">
                <x-forms.input data-menu-filter type="text" icon="magnifying-glass" placeholder="Buscar no menu" autocomplete="off" />
            </div>
            <p data-menu-empty class="hidden px-1 py-3 text-center text-hdr-sm text-faint">Nenhum item encontrado.</p>
        </div>

        {{-- account popover --}}
        <div id="account-popover" popover role="menu"
            class="{{ $popoverBase }} right-3.5 top-[60px] w-[250px] p-1.5">
            <div class="mb-1 flex items-center gap-[11px] border-b border-line px-2 pb-3 pt-2">
                <x-layouts.header-avatar :user="$user" :slot-id="HeaderAvatar::SLOT_POPOVER" />
                <div>
                    <div class="text-hdr-sm font-semibold text-ink">{{ $user?->name }}</div>
                    <div class="mt-px text-hdr-xs text-muted">{{ $user?->accountLabel() }}</div>
                </div>
            </div>
            {{-- Hidden during a support visit, for the same reason "Visão
                 geral" points elsewhere: the agent's own account lives in
                 AKOP's organization, so binding it under the entered tenant
                 answers 404. Your own settings are not part of supporting
                 somebody else — leave the visit first. --}}
            @unless (App\Support\Superadmin\SupportSession::isActive())
                <button type="button" data-ak-modal-open="main-modal" data-ak-modal-url="{{ route('profile.edit', $user) }}" class="{{ $acctMenuItem }}"><x-heroicon-o-user-circle />Minha conta</button>
            @endunless
            @can('superadmin')
                <a href="{{ route('reference.kit') }}" class="{{ $acctMenuItem }}"><x-heroicon-o-rectangle-group />Componentes</a>
            @endcan
            <div class="my-[5px] h-px bg-line"></div>
            {{-- background color picker (session, persisted in the browser) --}}
            <div class="px-2.5 pb-1 pt-2">
                <div class="mb-2.5 flex items-center gap-[9px] text-hdr-xs font-bold uppercase tracking-[0.05em] text-faint [&_svg]:size-icon">
                    <x-heroicon-o-swatch />Cor de fundo
                </div>
                <div class="flex flex-wrap items-center gap-[9px] px-px" id="wash-swatch-row">
                    @php
                        // Two families, the same RGB pair as the source of truth:
                        //  · gradient (a + b) — 'a' is the highlight, pinned to the top-left corner, and
                        //    'b' is the dominant color: it takes over at 38% of the diagonal and holds to the base.
                        //    Without that plateau the gradient becomes a continuous transition and disappears —
                        //    the paint has to cover most of the screen for the background to really have color.
                        //  · solid (a only)  — the same paint flat across the whole background.
                        // Each entry yields two strings: the page wash and the picker chip
                        // (high alpha, otherwise the 26px swatches would blend white into each other).
                        $washes = [
                            ['n' => 'Sem cor', 'a' => null,          'b' => null],
                            ['n' => 'Aurora',  'a' => '242,158,178', 'b' => '126,170,226'],
                            ['n' => 'Névoa',   'a' => '108,158,226', 'b' => '142,128,214'],
                            // Sálvia and Areia need a hue jump, not just a tone shift: green→petrol-blue
                            // and amber→earth-pink sat a few degrees apart and the gradient read as a
                            // single color. They now run from lime to teal and from gold to terracotta —
                            // the pair stays in the same family, but with contrast.
                            ['n' => 'Sálvia',  'a' => '218,221,135', 'b' => '88,170,180'],
                            ['n' => 'Areia',   'a' => '240,196,96',  'b' => '206,116,96'],
                            ['n' => 'Lilás',   'a' => '156,132,224', 'b' => '228,152,196'],

                            ['n' => 'Rosa',     'a' => '242,158,178', 'b' => null],
                            ['n' => 'Azul',     'a' => '126,170,226', 'b' => null],
                            ['n' => 'Verde',    'a' => '130,186,146', 'b' => null],
                            ['n' => 'Âmbar',    'a' => '222,176,110', 'b' => null],
                            ['n' => 'Violeta',  'a' => '156,132,224', 'b' => null],
                            ['n' => 'Argila',   'a' => '206,120,98',  'b' => null],
                        ];
                    @endphp
                    @foreach ($washes as $w)
                        @php
                            if (! $w['a']) {
                                $wash = 'linear-gradient(transparent, transparent)';
                                $chip = '#ffffff';
                            } elseif ($w['b']) {
                                $wash = "linear-gradient(155deg, rgba({$w['a']},.26) 0%, rgba({$w['b']},.30) 45%, rgba({$w['b']},.30) 100%)";
                                $chip = "linear-gradient(155deg, rgba({$w['a']},.9) 0%, rgba({$w['b']},.9) 45%, rgba({$w['b']},.9) 100%)";
                            } else {
                                $wash = "linear-gradient(rgba({$w['a']},.26), rgba({$w['a']},.26))";
                                $chip = "rgba({$w['a']},.9)";
                            }
                        @endphp
                        <x-forms.swatch :label="$w['n']" data-wash="{{ $wash }}" style="background:{{ $chip }}" />
                    @endforeach
                </div>
            </div>
            <div class="my-[5px] h-px bg-line"></div>
            <form method="POST" action="{{ route('login.destroy') }}">
                @csrf
                @method('DELETE')
                <button type="submit" class="{{ $acctMenuItem }} text-[#b23b3b] [&_svg]:text-[#b23b3b] hover:bg-[#fbf1f1]"><x-heroicon-o-arrow-right-on-rectangle />Sair</button>
            </form>
        </div>
    </header>

    {{-- Everything under the top band: the breadcrumb row, then the page.
         The window itself never scrolls (`overflow-hidden` on body) — only
         `[data-page-scroll]` does, so the row stays put and the scrollbar
         runs beside the content alone, from the row down.

         `max-w-[1180px]` is the reading column every page lives in, and the
         row tracks it. `fluid` drops it for the one kind of page that is not
         read but scanned sideways: the agenda's week board, where the
         constraint would mean scrolling past three columns that had room to
         be on screen. `h-dvh` and not `h-screen` so mobile browser chrome
         does not cut the last row off.

         Section anchors (`scroll-mt-*`) and anything `sticky` inside a page
         measure from the top of the scroll container now, not from the
         viewport — the 60px band and the row are already outside it. --}}
    <div data-under-panel @if ($panelOpen) inert @endif class="flex h-dvh flex-col pt-[60px]">
        {{-- The breadcrumb row. Always rendered, even on a page with no
             trail, so every page starts at the same line. Fully opaque
             `bg-surface` rather than a translucent frosted tone: nothing
             scrolls behind it any more, but it is the top edge of the white
             column the page continues in.

             The wrapper is here only to reserve a scrollbar gutter, and it has
             to match the one on `[data-page-scroll]` below. The page column is
             centered inside the scroll container, whose scrollbar (3px,
             `scrollbar.css`) takes width the row never had — so without the
             same reservation here the row was centered on a box 3px wider and
             sat 1.5px to the right of the column under it. `scrollbar-gutter`
             only applies to a box that can overflow, hence `overflow-hidden`,
             which also means a popover hung off `actions` would be clipped:
             put its panel in `#app-header` with the others. --}}
        @if ($navbar)
        <div class="shrink-0 overflow-hidden [scrollbar-gutter:stable]">
            <div data-navbar-row @class([
                'mx-auto flex h-[60px] w-full items-center justify-between gap-3 border-b border-line bg-surface px-card',
                'max-w-[1180px]' => ! $fluid,
            ])>
                {{-- `min-w-0` lets the `truncate` on each crumb do its job on a
                     narrow screen instead of pushing the actions off the row. --}}
                <div @class([
                    'flex min-w-0 items-center gap-2.5 text-sm text-faint [&_svg]:h-3.5 [&_svg]:w-3.5 text-center',
                    // An identity put here stands in the middle of the row.
                    'grow justify-center' => isset($leading),
                ])>
                    {{-- A page with no trail may put its own identity here
                         instead (the home shows the organization's mark). --}}
                    @isset($leading)
                        {{ $leading }}
                    @endisset

                    @if ($breadcrumbs)
                        <div class="flex min-w-0 items-center gap-[7px]">
                            @foreach ($breadcrumbs as $crumb)
                                @if (! $loop->last)
                                    <a href="{{ $crumb['href'] }}" class="truncate text-faint no-underline transition-colors duration-150 hover:text-body">{{ $crumb['label'] }}</a>
                                    <x-heroicon-o-chevron-right class="shrink-0 text-faint" />
                                @else
                                    <b class="truncate font-semibold text-ink">{{ $crumb['label'] }}</b>
                                @endif
                            @endforeach
                        </div>
                    @endif
                </div>

                @isset($actions)
                    <div class="flex shrink-0 items-center gap-2">
                        {{ $actions }}
                    </div>
                @endisset
            </div>
        </div>
        @endif

        {{-- `full-height` turns this from a scroller into a fixed-height flex
             column: the page's own children then take `flex-1 min-h-0` and
             scroll inside themselves (see `.agents/rules/frontend.md`).
             `pb-20` goes only on the scrolling shape — bottom padding on a page
             that must end exactly at the fold just pushes it past one.

             `[scrollbar-gutter:stable]` is the same reservation as the row's
             wrapper above, on both shapes, so the two always center on the
             same width — and a page that grows past the fold does not shift
             its column sideways when the scrollbar appears. --}}
        <div data-page-scroll @class([
            'min-h-0 flex-1 [scrollbar-gutter:stable]',
            'overflow-y-auto scroll-smooth motion-reduce:scroll-auto' => ! $fullHeight,
            'flex flex-col overflow-hidden' => $fullHeight,
        ])>
            <main @class([
                'mx-auto bg-surface px-card pt-2',
                'max-w-[1180px]' => ! $fluid,
                'w-full' => $fluid,
                'pb-20' => ! $fullHeight,
                'flex min-h-0 w-full flex-1 flex-col' => $fullHeight,
            ])>
                {{-- Docks at the top of the scroll container, directly under
                     the row, spanning the same column the content lives in. --}}
                <x-toast-bar />

                {{ $slot }}
            </main>
        </div>
    </div>

    <x-alert-modal />

    {{-- Main Modal — content over AJAX (Modal.loadFromURLAndOpen) --}}
    <dialog id="main-modal" class="fixed inset-0 m-auto rounded-card border border-line-2 p-0 w-full max-w-lg shadow-2xl backdrop:bg-[rgba(26,26,46,.5)] animate-modal-in data-[state=closing]:animate-modal-out">
        <div data-loading class="flex items-center justify-center p-12">
            <x-loading-dots />
        </div>
        <div data-content></div>
    </dialog>

    {{-- Focus Modal — the same shell, wide enough for a flow that is laid out
         like a checkout (what the step is about on the left, the one thing to
         do on the right), and the whole screen on a phone. The WhatsApp setup
         is what opens here. --}}
    <dialog id="focus-modal" class="fixed inset-0 m-auto w-full max-w-[67.5rem] overflow-y-auto rounded-[1.5rem] border-0 bg-surface p-0 shadow-2xl backdrop:bg-[rgba(26,26,46,.55)] backdrop:backdrop-blur-sm animate-modal-in data-[state=closing]:animate-modal-out max-md:h-dvh max-md:max-h-none max-md:max-w-none max-md:rounded-none md:max-h-[calc(100dvh-3rem)]">
        <div data-loading class="flex items-center justify-center p-12">
            <x-loading-dots />
        </div>
        <div data-content></div>
    </dialog>

    {{-- Customer Palette — the customer list as a command palette, opened
         from the menu's "Clientes" or ⌘K on any screen (customer-palette.js).
         Hangs from the top rather than centred, so the field stays where it
         was while the list under it grows and shrinks with the search. --}}
    <dialog id="customer-palette" aria-label="Buscar cliente"
        class="fixed inset-0 mx-auto mb-auto mt-4 w-[calc(100%-2rem)] max-w-3xl overflow-hidden rounded-card border border-line-2 bg-surface p-0 shadow-2xl backdrop:bg-[rgba(26,26,46,.35)] animate-modal-in data-[state=closing]:animate-modal-out sm:mt-[10vh]">
        <div data-loading class="flex items-center justify-center p-12">
            <x-loading-dots />
        </div>
        <div data-content></div>
    </dialog>

    {{-- AKOP Pro support working inside this organization. Renders nothing at
         all when nobody is — see the component. --}}
    <x-superadmin.support-banner />

    {{-- Side Panel — generic shell, content over AJAX.
         z-index above #app-header (z-index:60) so the panel — including its own
         header and close button — is never hidden behind the top band.
         `data-size` comes from the opener's `data-ak-panel-size`: `wide` is a
         customer, 3/4 of the screen from `md` and all of it below (the
         attribute outranks the breakpoint widths).

         A page can also arrive with the panel open, through the `panel` slot:
         `<x-slot:panel size="wide" closes-to="/url">` — the header band and
         the page are then drawn `inert`, as side-panel.js makes them for a
         panel it opens (`[data-under-panel]`). That is what
         `/customers/{id}` is — the list, with that customer's panel drawn by
         the server, so the link works with no script and an `#anchor` in it
         is found inside the panel. `closes-to` is the address the bar goes to
         when that panel is closed (side-panel.js). --}}
    <div id="side-panel-overlay"
        @class([
            'fixed inset-0 z-[70] bg-[rgba(26,26,46,.3)] transition-opacity duration-300',
            'opacity-0 pointer-events-none' => ! $panelOpen,
        ])
        data-ak-panel-close>
    </div>

    <aside id="side-panel"
        data-size="{{ $panelOpen ? $panel->attributes->get('size', 'default') : 'default' }}"
        @if ($panelOpen && $panel->attributes->has('closes-to')) data-closes-to="{{ $panel->attributes->get('closes-to') }}" @endif
        @class([
            'fixed top-0 right-0 z-[80] flex h-full w-full lg:w-[28rem] xl:w-[32rem] data-[size=wide]:md:w-3/4 flex-col bg-surface text-ink shadow-2xl transition-transform duration-300',
            'translate-x-full' => ! $panelOpen,
        ])>
        <div data-panel-placeholder @class(['flex flex-1 items-center justify-center', 'hidden' => $panelOpen])>
            <x-loading-dots />
        </div>

        @if ($panelOpen)
            <div data-panel-content class="@container/panel flex h-full flex-col">{{ $panel }}</div>
        @endif
    </aside>

    @stack('scripts')
</body>
</html>
