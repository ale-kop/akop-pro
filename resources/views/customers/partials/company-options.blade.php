<div id="{{ $slotId }}" class="flex flex-col">
    @foreach ($companies as $company)
        {{-- A row, not a control, so it is a bare <button> rather than an
             `x-forms.button` — the same choice `companies/partials/list` makes
             with its `<a>` rows, and for the same reason: a list of records is
             not a stack of buttons. It is a *submit* button all the same, never
             `type="button"`, because it carries `data-ak-ajax` (AGENTS.md). --}}
        <button
            data-ak-company-option
            data-ak-ajax="customer-company-form"
            data-ak-action="{{ route('customers.company.update', [$customer, $company]) }}"
            @class([
                '-mx-2 flex w-full items-center gap-3 rounded-field px-2 py-2.5 text-left transition-colors hover:bg-raised focus-visible:bg-raised focus-visible:outline-none',
                'bg-accent-soft' => $customer->company_id === $company->getKey(),
            ])
        >
            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-field bg-raised text-muted">
                <x-heroicon-o-building-office class="size-icon" />
            </span>

            <span class="min-w-0 flex-1 truncate text-sm font-medium text-ink">{{ $company->name }}</span>

            <span class="shrink-0 text-xs text-faint">
                {{ $company->customers_count === 1 ? '1 cliente' : $company->customers_count.' clientes' }}
            </span>
        </button>
    @endforeach

    @if ($canCreate())
        {{-- The offer to create, and the only thing on this screen that can.
             It carries the typed name in a hidden field rather than reading
             the search box, so what gets created is exactly the string this
             list was drawn for — including the case and the accents, which are
             the company's own spelling from here on. --}}
        <form id="customer-company-create-form" @class(['mt-1 border-t border-line pt-1' => $companies->isNotEmpty()])>
            @csrf
            <input type="hidden" name="name" value="{{ $search }}">

            <button
                data-ak-company-option
                data-ak-ajax="customer-company-create-form"
                data-ak-action="{{ route('customers.company.store', $customer) }}"
                class="-mx-2 flex w-full items-center gap-3 rounded-field px-2 py-2.5 text-left transition-colors hover:bg-raised focus-visible:bg-raised focus-visible:outline-none"
            >
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-field bg-accent-soft text-accent-ink">
                    <x-heroicon-o-plus class="size-icon" />
                </span>

                <span class="min-w-0 flex-1 truncate text-sm text-body">
                    Criar <b class="font-medium text-ink">{{ $search }}</b> e vincular
                </span>
            </button>
        </form>
    @endif

    @if ($companies->isEmpty() && ! $canCreate())
        {{-- Only reachable with an empty box on an organization that has no
             companies at all: a search that matched nothing always has the
             create row above, which says more than "nenhum resultado" would. --}}
        <p class="py-2 text-sm text-muted">
            Nenhuma empresa ainda. Digite o nome da primeira aí em cima.
        </p>
    @endif
</div>
