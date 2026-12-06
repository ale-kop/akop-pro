@php
    // Sticky, so the letter a row belongs to stays in view while it scrolls
    // under it — the scroll container is the palette's, see x-customers.palette.
    $separator = 'sticky top-0 z-[1] bg-surface/95 px-4 pb-1.5 pt-3 text-xs font-bold uppercase tracking-[0.06em] backdrop-blur-sm';
@endphp

<div id="{{ $slotId }}" role="listbox" aria-label="Clientes">
    @if ($awaiting->isEmpty() && $letters->isEmpty() && $colleagues->isEmpty())
        <div class="px-6 py-14 text-center text-sm">
            <x-heroicon-o-users class="mx-auto size-6 text-faint" />
            <p class="mt-4 font-semibold text-ink">Nenhum cliente encontrado.</p>
            <p class="mt-1 text-muted">Confira a grafia ou busque por outra parte do nome.</p>
        </div>
    @else
        @if ($awaiting->isNotEmpty())
            <div role="group" aria-label="Aguardando você">
                <div class="{{ $separator }} text-hot">Aguardando você</div>
                @foreach ($awaiting as $customer)
                    <x-customers.list-row :customer="$customer" />
                @endforeach
            </div>
        @endif

        @foreach ($letters as $letter => $group)
            <div role="group" aria-label="{{ $letter }}">
                <div class="{{ $separator }} text-muted">{{ $letter }}</div>
                @foreach ($group as $customer)
                    <x-customers.list-row :customer="$customer" />
                @endforeach
            </div>
        @endforeach

        {{-- Only the viewer's own conversations with teammates. Nobody else
             sees these, which is why they sit apart from the customers. --}}
        @if ($colleagues->isNotEmpty())
            <div role="group" aria-label="Colegas">
                <div class="{{ $separator }} text-muted">Colegas</div>
                @foreach ($colleagues as $customer)
                    <x-customers.list-row :customer="$customer" />
                @endforeach
            </div>
        @endif

        {{-- The list is cut at CustomerList::LIMIT, and the search is on the
             server for exactly that reason — saying so is what keeps a
             customer past the cap from reading as one who does not exist. --}}
        @if ($capped)
            <p class="px-4 pb-2 pt-4 text-xs text-faint">
                Mostrando os primeiros {{ \App\View\Components\Customers\CustomerList::LIMIT }} clientes. Digite o nome para encontrar os outros.
            </p>
        @endif
    @endif
</div>
