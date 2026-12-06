{{-- Rows sit directly on the page, separated only by a rule — no card around
     the list. See `.agents/rules/frontend.md`: a list of many records is not a
     box, and `customers/partials/list.blade.php` is the same shape. --}}
<div id="{{ $slotId }}">
    @if ($companies->isEmpty())
        {{-- Two different silences, said differently. A filter that matched
             nothing is the reader's own doing and needs no explanation; an
             empty table is a real organization that has not added one yet, and
             "nenhum resultado" there would read as a search bug. --}}
        @if (filled($search))
            <p class="text-sm text-muted">Nenhuma empresa com esse nome.</p>
        @else
            <p class="text-sm text-muted">
                Nenhuma empresa ainda. Crie a primeira no campo abaixo — ou pela ficha
                de um cliente, no campo Empresa.
            </p>
        @endif
    @else
        <div class="flex flex-col">
            @foreach ($companies as $company)
                <a
                    href="{{ route('companies.show', $company) }}"
                    class="-mx-2 flex items-center gap-4 rounded-field border-t border-line px-2 py-3.5 transition-colors first:border-t-0 hover:bg-raised"
                >
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-field bg-raised text-muted">
                        <x-heroicon-o-building-office class="size-icon" />
                    </span>

                    <div class="min-w-0 flex-1">
                        <div class="truncate text-sm font-medium text-ink">{{ $company->name }}</div>
                        <div class="mt-0.5 truncate text-xs text-muted">{{ $company->cnpj ?? 'Sem CNPJ' }}</div>
                    </div>

                    <span class="hidden shrink-0 rounded-full bg-raised px-2.5 py-1 text-xs font-medium text-muted sm:inline">
                        {{ $company->customers_count === 1 ? '1 cliente' : $company->customers_count.' clientes' }}
                    </span>

                    <x-heroicon-o-chevron-right class="size-icon shrink-0 text-faint" />
                </a>
            @endforeach
        </div>
    @endif
</div>
