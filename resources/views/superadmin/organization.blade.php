@php
    use App\Enums\UsagePayer;
    use App\Support\Usage\Money;
@endphp

<x-layouts.layout :title="$organization->name" :breadcrumbs="[
    ['label' => 'Início', 'href' => route('profile.show', auth()->user())],
    ['label' => 'Suporte AKOP Pro', 'href' => route('superadmin.index')],
    ['label' => $organization->name],
]">
    <div class="mx-auto max-w-[680px]">
        <div class="font-display text-2xl font-semibold leading-[1.15] tracking-[-0.02em] text-ink">
            {{ $organization->name }}
        </div>
        <p class="mt-2 text-sm text-muted">
            {{ $organization->members() }} {{ $organization->members() == 1 ? 'pessoa' : 'pessoas' }}
            · cliente desde {{ $organization->createdAt->format('d/m/Y') }}
            · <a href="{{ route('superadmin.audit', ['organizacao' => $organization->id]) }}"
                class="font-medium text-accent hover:underline">visitas do suporte</a>
        </p>

        <div class="mt-10">
            <x-section-title>Entrar como suporte</x-section-title>

            {{-- A tinted banner because there is something to act on, which is
                 the one place the design system reserves it for. --}}
            <div class="mt-4 rounded-field border border-hot-soft bg-hot-soft px-4 py-3">
                <div class="flex items-start gap-3">
                    <x-heroicon-o-lifebuoy class="size-icon mt-0.5 shrink-0 text-hot" />
                    <div class="text-sm leading-relaxed text-body">
                        Você entra <span class="font-medium text-ink">como você mesmo</span>, com o
                        tenant trocado — nada fica gravado no nome de outra pessoa. A visita dura
                        {{ \App\Support\Superadmin\SupportSession::MINUTES }} minutos, começa
                        <span class="font-medium text-ink">somente leitura</span>, e tudo que você
                        fizer lá dentro é registrado.
                    </div>
                </div>

                <form id="enter-support" method="POST" class="mt-3 flex flex-wrap items-end gap-3"
                    action="{{ route('superadmin.support.store', ['organizationId' => $organization->id]) }}">
                    @csrf

                    <div class="min-w-[220px] flex-1">
                        <x-forms.field label="Confirme sua senha" for="support-password">
                            <x-forms.input
                                id="support-password"
                                name="password"
                                type="password"
                                icon="lock-closed"
                                autocomplete="current-password"
                                required
                            />
                        </x-forms.field>
                    </div>

                    <x-forms.button>Entrar em {{ $organization->name }}</x-forms.button>
                </form>

                @error('password')
                    <p class="mt-2 text-sm text-bad">{{ $message }}</p>
                @enderror
            </div>
        </div>

        <div class="mt-10">
            <x-section-title>O que consumiu</x-section-title>

            <x-superadmin.month-nav :month="$month" :month-label="$monthLabel" />

            @if ($byPayer->isEmpty())
                {{-- Nothing to act on, so plain text and not a tinted banner. --}}
                <p class="mt-6 text-sm text-muted">Nenhum consumo registrado neste mês.</p>
            @else
                @foreach ($byPayer as $payer => $rows)
                    @php($payerCase = UsagePayer::tryFrom($payer))

                    <div class="mt-8 first:mt-6">
                        {{-- The label carries the meaning through colour rather
                             than through a border, which is what keeps this a
                             page instead of two boxes. --}}
                        <div class="text-xs font-bold uppercase tracking-[0.06em] {{ $payerCase === UsagePayer::Akop ? 'text-accent' : 'text-good' }}">
                            {{ $payerCase?->label() ?? $payer }}
                        </div>

                        @foreach ($rows as $row)
                            <div class="flex items-baseline gap-4 border-t border-line py-3">
                                <div class="min-w-0 flex-1">
                                    <div class="truncate text-sm text-ink">{{ $row->label }}</div>
                                    <div class="mt-0.5 text-xs text-muted">
                                        {{ $row->events }} {{ $row->events == 1 ? 'evento' : 'eventos' }}
                                        @if ($row->unpriced > 0)
                                            · <span class="text-hot">{{ $row->unpriced }} sem preço na tabela</span>
                                        @endif
                                    </div>
                                </div>

                                <div class="shrink-0 text-sm tabular-nums text-ink">
                                    {{ Money::format($row->currency, $row->cost_micros === null ? null : (int) $row->cost_micros) }}
                                </div>
                            </div>
                        @endforeach

                        <div class="flex items-baseline gap-4 border-t-2 border-line-2 py-3 text-sm font-medium">
                            <div class="min-w-0 flex-1 text-muted">Total</div>
                            <div class="shrink-0 tabular-nums {{ $payerCase === UsagePayer::Akop ? 'text-accent' : 'text-good' }}">
                                {{ Money::each($rows->groupBy('currency')->map(fn ($group) => (int) $group->sum('cost_micros'))->all()) }}
                            </div>
                        </div>
                    </div>
                @endforeach

                <p class="mt-6 text-xs leading-relaxed text-meta">
                    "Sem preço na tabela" não é grátis: o consumo foi medido e guardado, mas o
                    modelo ou a categoria não tem preço em <span class="font-mono">config/akop.php</span>,
                    então fica de fora da soma em vez de entrar como zero. A transcrição de áudio é o
                    caso conhecido — a OpenAI cobra por duração, não por token.
                </p>
            @endif
        </div>
    </div>
</x-layouts.layout>
