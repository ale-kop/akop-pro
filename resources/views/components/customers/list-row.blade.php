@props(['customer'])

@php $thread = $customer->isColleagueThread(); @endphp

{{-- One option of the customer palette. Choosing it opens the customer in the
     side panel, the way every link to a customer does (x-customers.link).

     A colleague thread asks for no preview: the preview is contact, deals and
     summary — what CustomerPolicy::sell guards — and a thread has none of
     them. Its pane is the template below, drawn in the browser. --}}
<x-customers.link
    :customer="$customer"
    id="customer-option-{{ $customer->id }}"
    role="option"
    aria-selected="false"
    tabindex="-1"
    data-palette-option
    :data-preview-url="$thread ? null : route('customers.preview', $customer)"
    class="group mx-2 flex select-none items-center gap-3 rounded-field px-2.5 py-2 text-ink no-underline aria-selected:bg-raised"
>
    <x-avatar :src="$customer->avatarUrl()" :initials="$customer->initials()" class="h-8 w-8 shrink-0 text-xs" />

    <div class="min-w-0 flex-1">
        <div class="truncate text-sm font-medium text-ink">{{ $customer->name ?: 'Sem nome' }}</div>
        {{-- The last message's words only for the person it is attributed to:
             everybody else gets the contact line a customer with no history
             shows. A list read every few minutes is the whole conversation,
             one line at a time. --}}
        <div class="mt-0.5 truncate text-xs text-muted">
            @if ($customer->latestInteraction?->content !== null && $customer->latestInteraction->textVisibleTo(auth()->user()))
                {{ $customer->latestInteraction->content }}
            @else
                {{ $customer->whatsapp_number ?? $customer->phone ?? $customer->email ?? '—' }}
            @endif
        </div>
    </div>

    @if ($thread)
        <x-customers.colleague-badge />
    @elseif ($customer->latestInteraction)
        <span class="shrink-0 text-xs text-faint">
            {{ $customer->latestInteraction->occurred_at->diffForHumans() }}
        </span>
    @endif

    <x-heroicon-o-chevron-right class="hidden size-icon shrink-0 text-faint group-aria-selected:block" />

    @if ($thread)
        <template data-palette-preview-inline>
            <div class="flex flex-col items-center px-6 py-8 text-center">
                <x-avatar :src="$customer->avatarUrl()" :initials="$customer->initials()" class="h-16 w-16 text-lg" />
                <div class="mt-3 font-display text-lg font-semibold text-ink">{{ $customer->name }}</div>
                <div class="mt-2"><x-customers.colleague-badge /></div>
                <p class="mt-4 text-sm text-muted">Conversa com um colega da equipe. Só você vê.</p>
            </div>
        </template>
    @endif
</x-customers.link>
