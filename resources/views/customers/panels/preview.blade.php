@php
    $read = $customer->latestReadConversationInsight?->content;
    $openDeals = \App\Support\Customers\OpenDeals::for($customer)->label();
@endphp

{{-- The preview pane of the customer palette: who this is and how to reach
     them, while the arrows move through the list. Read-only on purpose — the
     pane is redrawn on every row the highlight crosses, so an edit started
     here would be lost to the next arrow press. Editing is on the customer's
     own content, one Enter away. --}}
<div class="flex min-h-full flex-col">
    <div class="flex flex-none flex-col items-center px-6 pb-5 pt-6 text-center">
        <x-avatar :src="$customer->avatarUrl()" :initials="$customer->initials()" class="h-16 w-16 text-lg" />
        <div class="mt-3 max-w-full truncate font-display text-lg font-semibold text-ink">{{ $customer->name ?: 'Sem nome' }}</div>
        {{-- The same anchor line the customer's screen and the assistant
             show, from the same place: `deals`. --}}
        @if ($openDeals || $customer->assignedTo)
            <div class="mt-0.5 max-w-full truncate text-sm text-muted">
                {{ $openDeals }}
                @if ($openDeals && $customer->assignedTo) · @endif
                {{ $customer->assignedTo?->name }}
            </div>
        @endif
    </div>

    <div class="flex flex-1 flex-col gap-5 border-t border-line px-6 py-5">
        <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-2 text-sm">
            @foreach ([
                'WhatsApp' => $customer->whatsapp_number,
                'Telefone' => $customer->phone,
                'E-mail' => $customer->email,
                'Empresa' => $customer->company?->name,
            ] as $label => $value)
                <dt class="text-muted">{{ $label }}</dt>
                <dd @class(['truncate', 'text-body' => filled($value), 'text-faint' => blank($value)])>{{ filled($value) ? $value : '—' }}</dd>
            @endforeach
        </dl>

        {{-- Who they are, never what to do about them. The advice is a model
             call against the live record and this pane is drawn on every row
             the highlight crosses — it belongs on the customer's own content,
             where pressing for it is a decision somebody made. --}}
        @if (! empty($read['summary']))
            <div>
                <div class="text-xs font-bold uppercase tracking-[0.05em] text-faint">Quem é</div>
                <p class="mt-1.5 text-sm leading-relaxed text-body">{{ $read['summary'] }}</p>
            </div>

            @if (! empty($read['topics']))
                <div>
                    <div class="text-xs font-bold uppercase tracking-[0.05em] text-faint">Assuntos</div>
                    <ul class="mt-1.5 list-disc pl-5">
                        @foreach (array_slice((array) $read['topics'], 0, 3) as $topic)
                            <li class="text-sm leading-relaxed text-body">{{ $topic }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
        @else
            <p class="text-sm text-muted">Ainda não sabemos quem é esse cliente.</p>
        @endif
    </div>

    <div class="flex-none border-t border-line p-4">
        <x-customers.link :customer="$customer" variant="primary" class="w-full">Abrir cliente</x-customers.link>
    </div>
</div>
