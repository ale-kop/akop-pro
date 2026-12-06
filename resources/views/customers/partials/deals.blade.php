<div id="{{ $slotId }}" class="scroll-mt-1">

    <div class="flex items-center justify-between">
        <x-section-title>Negócios</x-section-title>
        <span class="text-xs text-faint">{{ $deals->count() }}</span>
    </div>

    @if ($deals->isEmpty())
        <p class="mt-3 text-sm text-muted">Nenhum contexto ainda.</p>
    @else
        <div class="mt-2 flex flex-col">
            @foreach ($deals as $deal)
                @if ($deal->status === \App\Enums\DealStatus::Open)
                    <form id="context-{{ $deal->id }}-won-form" class="contents">
                        @csrf
                        @method('PATCH')
                    </form>
                    <form id="context-{{ $deal->id }}-lost-form" class="contents">
                        @csrf
                        @method('PATCH')
                    </form>
                @endif
                <form id="context-{{ $deal->id }}-delete-form" class="contents">
                    @csrf
                    @method('DELETE')
                </form>

                {{-- The row reads as text; its actions have no frame, so three
                     boxed buttons do not outweigh the title they act on. --}}
                <div class="group/deal flex items-center gap-2 border-t border-line py-2.5 first:border-t-0">
                    <div class="min-w-0 grow">
                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                            <span class="truncate text-sm font-medium text-ink">{{ $deal->title }}</span>
                            @if ($deal->status !== \App\Enums\DealStatus::Open)
                                <span @class([
                                    'rounded-full px-2 py-0.5 text-xs font-medium',
                                    'bg-good-soft text-good-ink' => $deal->status === \App\Enums\DealStatus::Won,
                                    'bg-bad-soft text-bad-ink' => $deal->status === \App\Enums\DealStatus::Lost,
                                ])>{{ $deal->status->label() }}</span>
                            @endif
                        </div>

                        <div class="mt-0.5 flex flex-wrap items-center gap-x-2.5 gap-y-1 text-xs text-muted">
                            <span>
                                @if ($deal->closed_at)
                                    Fechado {{ $deal->closed_at->diffForHumans() }}
                                @else
                                    Aberto {{ $deal->opened_at->diffForHumans() }}
                                @endif
                            </span>

                            @if ($deal->user)
                                <span>· {{ $deal->user->name }}</span>
                            @endif
                        </div>
                    </div>

                    <div class="flex shrink-0 items-center">
                        @if ($deal->status === \App\Enums\DealStatus::Open)
                            <x-forms.button
                                type="button"
                                variant="icon"
                                class="h-8! w-8! shrink-0 border-0! bg-transparent! text-faint hover:text-good!"
                                data-ak-ajax="context-{{ $deal->id }}-won-form"
                                data-ak-action="{{ route('customers.deals.mark-won', [$customer, $deal]) }}"
                                aria-label="Marcar como ganho"
                                title="Marcar como ganho"
                            >
                                <x-heroicon-o-check-circle />
                            </x-forms.button>
                            <x-forms.button
                                type="button"
                                variant="icon"
                                class="h-8! w-8! shrink-0 border-0! bg-transparent! text-faint hover:text-bad!"
                                data-ak-ajax="context-{{ $deal->id }}-lost-form"
                                data-ak-action="{{ route('customers.deals.mark-lost', [$customer, $deal]) }}"
                                aria-label="Marcar como perdido"
                                title="Marcar como perdido"
                            >
                                <x-heroicon-o-x-circle />
                            </x-forms.button>
                        @endif
                        <x-forms.button
                            type="button"
                            variant="icon"
                            class="h-8! w-8! shrink-0 border-0! bg-transparent! text-faint hover:text-bad!"
                            data-ak-ajax="context-{{ $deal->id }}-delete-form"
                            data-ak-action="{{ route('customers.deals.destroy', [$customer, $deal]) }}"
                            aria-label="Excluir contexto"
                            title="Excluir"
                        >
                            <x-heroicon-o-trash class="size-icon-xs!" />
                        </x-forms.button>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    {{-- The field stays out of the way until somebody means to open one — a
         text box always on screen reads as a form waiting to be filled. --}}
    <div class="mt-3">
        <x-forms.button type="button" variant="link" class="text-sm! no-underline!"
            data-ak-toggle="customer-{{ $customer->id }}-context-form" data-ak-toggle-classes="hidden flex">
            <x-heroicon-o-plus class="size-icon-xs!" />
            Novo negócio
        </x-forms.button>
    </div>

    <form id="customer-{{ $customer->id }}-context-form" class="mt-2 hidden items-center gap-2">
        @csrf
        <x-forms.input name="title" placeholder="Nome do negócio…" class="grow" />
        <x-forms.button
            variant="icon"
            data-ak-ajax="customer-{{ $customer->id }}-context-form"
            data-ak-action="{{ route('customers.deals.store', $customer) }}"
            aria-label="Criar negócio"
        >
            <x-heroicon-o-plus />
        </x-forms.button>
    </form>
</div>
