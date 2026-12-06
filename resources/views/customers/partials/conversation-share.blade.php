{{--
    "Compartilhar conversa" — `#main-modal`'s content, offered only to somebody
    who owns WhatsApp rows with this customer (CustomerPolicy::share).

    Three steps on one screen, each its own slot: a period, the preview of
    exactly what the link would hold, and the owner's live links. The preview is
    not decoration — issuing keeps only the rows whose words still match what
    was drawn here (ConversationSharing::issue()).
--}}
<x-dialog-header eyebrow="Conversa">Compartilhar conversa</x-dialog-header>

<div class="flex max-h-[75vh] flex-col gap-5 overflow-y-auto px-5 py-4">
    <p class="text-sm text-muted">
        Só entram as suas mensagens com {{ $customer->name }}: as que chegaram e as que saíram pelo seu número.
        Quem abrir o link lê apenas o texto delas, sem arquivos e sem o resto da ficha.
    </p>

    <form id="conversation-share-period-form" class="flex flex-wrap items-end gap-2">
        @csrf

        <x-forms.field label="De" class="min-w-36 flex-1">
            <x-forms.input type="date" name="from" :value="now()->subDays(6)->format('Y-m-d')" aria-label="Primeiro dia" />
        </x-forms.field>

        <x-forms.field label="Até" class="min-w-36 flex-1">
            <x-forms.input type="date" name="until" :value="now()->format('Y-m-d')" aria-label="Último dia" />
        </x-forms.field>

        <x-forms.button variant="ghost" class="shrink-0"
            data-ak-ajax="conversation-share-period-form"
            data-ak-action="{{ route('customers.shares.preview', $customer) }}">
            Ver prévia
        </x-forms.button>
    </form>

    <x-customers.conversation-share-preview :customer="$customer" />

    <x-customers.conversation-share-links :customer="$customer" />
</div>
