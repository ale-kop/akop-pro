{{-- The people at this company. A slot, because detaching one redraws it in
     place — and the count in the heading with it, which is the half a
     hand-rolled row removal would leave saying the old number. --}}
<div id="{{ $slotId }}" class="scroll-mt-1">
    <div class="flex items-center justify-between">
        <x-section-title>Clientes</x-section-title>
        <span class="font-mono text-xs text-meta">{{ $customers->count() }}</span>
    </div>

    @if ($customers->isEmpty())
        <p class="mt-3 text-sm text-muted">
            Ninguém vinculado a esta empresa ainda. Na ficha de um cliente, clique no
            campo <b class="font-medium text-body">Empresa</b> e escolha esta na lista.
        </p>
    @else
        <div class="mt-2 flex flex-col">
            @foreach ($customers as $customer)
                <form id="company-customer-{{ $customer->id }}-detach-form" class="contents">
                    @csrf
                    @method('DELETE')
                </form>

                <div class="flex items-center gap-4 border-t border-line py-3 first:border-t-0">
                    <x-customers.link :customer="$customer" class="-mx-2 flex min-w-0 flex-1 items-center gap-4 rounded-field px-2 py-0.5 transition-colors hover:bg-raised">
                        <x-avatar :src="$customer->avatarUrl()" :initials="$customer->initials()" class="h-9 w-9 shrink-0 text-sm" />

                        <div class="min-w-0 flex-1">
                            <div class="truncate text-sm font-medium text-ink">{{ $customer->name }}</div>
                            <div class="mt-0.5 truncate text-xs text-muted">
                                {{ $customer->job_title ?? $customer->whatsapp_number ?? $customer->phone ?? $customer->email ?? '—' }}
                            </div>
                        </div>
                    </x-customers.link>

                    <x-forms.button
                        type="button"
                        variant="icon"
                        class="shrink-0 hover:text-bad"
                        data-ak-ajax="company-customer-{{ $customer->id }}-detach-form"
                        data-ak-action="{{ route('companies.customers.detach', [$company, $customer]) }}"
                        aria-label="Remover {{ $customer->name }} desta empresa"
                    >
                        <x-heroicon-o-x-mark class="size-icon-xs" />
                    </x-forms.button>
                </div>
            @endforeach
        </div>
    @endif
</div>
