<x-layouts.layout title="Empresas">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <div class="font-display text-2xl font-semibold leading-[1.15] tracking-[-0.02em] text-ink">Empresas</div>
            <div class="mt-1 text-sm text-muted">As organizações a que os seus clientes pertencem.</div>
        </div>
    </div>

    @php $filterUrl = route('companies.index'); @endphp

    <form id="companies-filter-form" class="mt-5 flex flex-col gap-3 sm:flex-row sm:items-center">
        <div class="sm:w-72">
            <x-forms.input
                name="filter[search]"
                icon="magnifying-glass"
                placeholder="Buscar por nome… (Enter)"
                value="{{ $filterSearch }}"
                data-ak-filters="{{ json_encode(['formId' => 'companies-filter-form', 'url' => $filterUrl, 'event' => 'keypress']) }}"
            />
        </div>
    </form>

    <div class="mt-5">
        <x-companies.index :companies="$companies" :search="$filterSearch" />
    </div>

    {{-- The same shape the customer's "novo negócio" form has: one field and a
         round + at the end of the list, not a modal. A company is a name —
         everything else about it is filled in on its own page, later, by
         somebody who has the CNPJ in front of them. --}}
    <form id="company-create-form" class="mt-4 flex items-center gap-2 border-t border-line pt-4">
        @csrf
        <input type="hidden" name="filter[search]" value="{{ $filterSearch }}">
        <x-forms.input name="name" placeholder="Nova empresa…" class="grow sm:max-w-sm" />
        <x-forms.button
            variant="icon"
            data-ak-ajax="company-create-form"
            data-ak-action="{{ route('companies.store') }}"
            aria-label="Criar empresa"
        >
            <x-heroicon-o-plus />
        </x-forms.button>
    </form>
</x-layouts.layout>
