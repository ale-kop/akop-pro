{{-- The customer palette as a page, and — with a `$customer` — that
     customer's panel already open over it: `/customers/{id}` is this page,
     not a page of its own. Everywhere else the palette opens as a dialog (the
     menu's "Clientes", ⌘K); this route stays because a support visit lands
     here, "É pessoal" sends people back here, and every customer link that
     leaves the app (WhatsApp, a notice, a mail) needs somewhere to arrive. --}}
<x-layouts.layout :title="isset($customer) ? ($customer->name ?: 'Cliente') : 'Clientes'">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <div class="font-display text-2xl font-semibold leading-[1.15] tracking-[-0.02em] text-ink">Clientes</div>
            <div class="mt-1 text-sm text-muted">Quem fala com a sua equipe pelo WhatsApp, e o histórico de cada conversa.</div>
        </div>
    </div>

    <x-customers.palette
        inline
        :stages="$stages"
        :search="$filterSearch"
        :stage="$filterStage"
        :filters="isset($customer) ? [] : null"
        class="mt-5 overflow-hidden rounded-card border border-line-2"
    />

    @isset($customer)
        <x-slot:panel size="wide" closes-to="{{ route('customers.index') }}">
            <x-customers.profile :customer="$customer" />
        </x-slot:panel>
    @endisset
</x-layouts.layout>
