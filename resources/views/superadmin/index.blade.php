@php
    use App\Enums\UsagePayer;
    use App\Support\Usage\Money;
@endphp

<x-layouts.layout title="Suporte AKOP Pro" :breadcrumbs="[
    ['label' => 'Início', 'href' => route('profile.show', auth()->user())],
    ['label' => 'Suporte AKOP Pro'],
]">
    <div class="mx-auto max-w-[860px]">
        <div class="font-display text-2xl font-semibold leading-[1.15] tracking-[-0.02em] text-ink">
            Suporte AKOP Pro
        </div>
        <p class="mt-2 text-sm leading-relaxed text-body">
            Área interna: não aparece na navegação e responde "página não encontrada"
            para quem não é superadmin. O acesso continua sendo concedido e revogado
            só pelo servidor, com <span class="font-mono text-xs text-muted">php artisan akop:superadmin</span>.
        </p>
        <p class="mt-3 text-sm">
            <a href="{{ route('superadmin.audit') }}" class="font-medium text-accent hover:underline">
                Registro de suporte
            </a>
            <span class="text-muted">— quem entrou em qual organização, e o que fez lá dentro.</span>
        </p>

        <div class="mt-10">
            <x-section-title>Consumo por organização</x-section-title>

            <x-superadmin.month-nav :month="$month" :month-label="$monthLabel" />

            {{-- The one thing somebody reading this screen has to understand
                 before reading the numbers, so it comes before them. --}}
            <p class="mt-4 text-sm leading-relaxed text-body">
                As duas colunas são dinheiros diferentes e <span class="font-medium text-ink">não se somam</span>:
                <span class="text-accent">custo AKOP</span> é o que nós pagamos (modelos de IA e o que
                o assistente envia do nosso número), e <span class="text-good">consumo da org</span> é o
                que sai pelo WhatsApp da própria organização e cai na fatura dela com a Meta.
                Um total único não seria a conta de ninguém.
            </p>

            @if ($organizations->isEmpty())
                <p class="mt-6 text-sm text-muted">Nenhuma organização cadastrada.</p>
            @else
                <div class="mt-6">
                    {{-- Column labels, not a table header: the rows below sit
                         directly on the page, separated only by a rule. --}}
                    <div class="flex items-center gap-4 pb-1 text-xs font-bold uppercase tracking-[0.06em] text-muted">
                        <div class="min-w-0 flex-1">Organização</div>
                        <div class="w-28 text-right sm:w-44">Custo AKOP</div>
                        <div class="hidden w-44 text-right sm:block">Consumo da org</div>
                    </div>

                    @foreach ($organizations as $organization)
                        @php($detail = route('superadmin.organizations.show', ['organizationId' => $organization->id, 'mes' => $month->format('Y-m')]))

                        {{-- Not one big link any more: the row carries two
                             destinations (the consumption and the way in), and
                             a link inside a link is not valid HTML. --}}
                        <div class="flex items-start gap-4 border-t border-line py-3.5">
                            <div class="min-w-0 flex-1">
                                <a href="{{ $detail }}" class="text-sm font-medium text-ink hover:text-accent hover:underline">
                                    {{ $organization->name }}
                                </a>

                                @if ($organization->description)
                                    <p class="mt-0.5 line-clamp-2 text-xs leading-relaxed text-body" title="{{ $organization->description }}">
                                        {{ $organization->description }}
                                    </p>
                                @endif

                                <div class="mt-1 text-xs leading-relaxed text-muted">
                                    @if ($organization->members() === 0)
                                        Ninguém na equipe
                                    @else
                                        {{ $organization->members() }} {{ $organization->members() == 1 ? 'pessoa' : 'pessoas' }}:
                                        @foreach ($organization->people as $person)
                                            <span class="text-body">{{ $person->name }}</span>@if ($person->role) <span class="text-meta">({{ $person->role }})</span>@endif{{ $loop->last ? '' : ',' }}
                                        @endforeach
                                    @endif
                                </div>

                                <div class="mt-0.5 text-xs text-muted">
                                    {{ $organization->events() }} eventos
                                    <span class="sm:hidden">· consumo {{ Money::each($organization->orgCost) }}</span>
                                </div>

                                <x-forms.button variant="link" href="{{ $detail }}#enter-support" class="mt-2">
                                    <x-heroicon-o-arrow-right-end-on-rectangle />
                                    Entrar como suporte
                                </x-forms.button>
                            </div>

                            <div class="w-28 shrink-0 text-right text-sm tabular-nums text-ink sm:w-44">
                                {{ Money::each($organization->akopCost) }}
                                @if ($organization->akopUnpriced > 0)
                                    {{-- A number that is knowingly incomplete has to say
                                         so where it is read, not in a footnote. --}}
                                    <span
                                        class="block text-xs text-hot"
                                        title="{{ $organization->akopUnpriced }} chamada(s) sem preço na tabela — não entram na soma"
                                    >+{{ $organization->akopUnpriced }} s/ preço</span>
                                @endif
                            </div>

                            <div class="hidden w-44 shrink-0 text-right text-sm tabular-nums text-body sm:block">
                                {{ Money::each($organization->orgCost) }}
                                @if ($organization->orgUnpriced > 0)
                                    <span
                                        class="block text-xs text-hot"
                                        title="{{ $organization->orgUnpriced }} mensagem(ns) sem preço na tabela"
                                    >+{{ $organization->orgUnpriced }} s/ preço</span>
                                @endif
                            </div>
                        </div>
                    @endforeach

                    {{-- Two totals, each within one payer. There is no third. --}}
                    <div class="flex items-center gap-4 border-t-2 border-line-2 py-3.5 text-sm font-medium">
                        <div class="min-w-0 flex-1 text-muted">
                            {{ $organizations->count() }} {{ $organizations->count() == 1 ? 'organização' : 'organizações' }}
                        </div>
                        <div class="w-28 shrink-0 text-right tabular-nums text-accent sm:w-44">
                            {{ Money::each(Money::sumByCurrency($organizations->pluck('akopCost'))) }}
                        </div>
                        <div class="hidden w-44 shrink-0 text-right tabular-nums text-good sm:block">
                            {{ Money::each(Money::sumByCurrency($organizations->pluck('orgCost'))) }}
                        </div>
                    </div>
                </div>

                <p class="mt-4 text-xs leading-relaxed text-meta">
                    {{ UsagePayer::Organization->label() }} mede o que saiu <span class="font-medium">pelo AKOP Pro</span>,
                    não a conta de WhatsApp da organização: no modo Business, o que o vendedor digita
                    no app do celular não passa pela API, não é cobrado pela Meta e não aparece aqui.
                    A contagem começou no dia em que o medidor subiu — não há histórico anterior.
                </p>
            @endif
        </div>
    </div>
</x-layouts.layout>
