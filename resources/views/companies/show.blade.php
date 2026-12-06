{{-- The breadcrumb trail is the way back, never an inline link in the body —
     see `.agents/rules/frontend.md`.

     One column, no boxes: the heading and the vertical space are what separate
     one section from the next. `customers/show.blade.php` is the reference. --}}
<x-layouts.layout :title="$company->name" :breadcrumbs="[
    ['label' => 'Empresas', 'href' => route('companies.index')],
    ['label' => $company->name],
]">
    <div class="mx-auto max-w-[680px]">
        <div class="flex items-start gap-3.5">
            <span class="flex h-14 w-14 shrink-0 items-center justify-center rounded-card bg-raised text-muted">
                <x-heroicon-o-building-office class="size-icon-lg" />
            </span>

            <div class="min-w-0 pt-0.5">
                {{-- The breadcrumb above still carries the old name until the
                     next load — one line of chrome, against re-rendering the
                     whole page shell for a rename. Same trade the customer's
                     own heading makes. --}}
                <x-forms.inline-edit
                    name="name"
                    :value="$company->name"
                    :action="route('companies.update', $company)"
                    :form-id="'company-'.$company->id.'-name-form'"
                    aria-label="Editar nome da empresa"
                    placeholder="Sem nome"
                    class="font-display text-2xl font-semibold leading-[1.15] tracking-[-0.02em] text-ink"
                />

                <div class="mt-1.5 flex flex-wrap items-center gap-x-5 gap-y-1.5 text-sm text-muted">
                    <div class="flex items-center gap-1.5">
                        CNPJ
                        <x-forms.inline-edit
                            name="cnpj"
                            :value="$company->cnpj"
                            :action="route('companies.update', $company)"
                            :form-id="'company-'.$company->id.'-cnpj-form'"
                            mask="cnpj"
                            aria-label="Editar CNPJ"
                            class="font-medium text-ink"
                        />
                    </div>
                </div>
            </div>
        </div>

        <div class="mt-6 flex flex-col gap-12 border-t border-line pt-8">
            <x-companies.customers :company="$company" :customers="$customers" />

            @can('delete', $company)
                <div>
                    <x-section-title>Apagar</x-section-title>

                    <p class="mt-3 text-sm text-muted">
                        Os clientes não são apagados — apenas deixam de mostrar esta empresa.
                    </p>

                    <form id="company-{{ $company->id }}-delete-form">
                        @csrf
                        @method('DELETE')
                    </form>

                    <x-forms.button
                        type="button"
                        variant="ghost"
                        {{-- `!` because the ghost variant already sets text-body:
                             between utilities of equal specificity what wins is
                             the order in the generated CSS, not the order in the
                             attribute. --}}
                        class="mt-3 text-bad! hover:bg-bad-soft!"
                        data-ak-ajax="company-{{ $company->id }}-delete-form"
                        data-ak-action="{{ route('companies.destroy', $company) }}"
                    >
                        Apagar empresa
                    </x-forms.button>
                </div>
            @endcan
        </div>
    </div>
</x-layouts.layout>
