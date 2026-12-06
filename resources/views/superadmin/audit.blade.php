<x-layouts.layout title="Registro de suporte" :breadcrumbs="[
    ['label' => 'Início', 'href' => route('profile.show', auth()->user())],
    ['label' => 'Suporte AKOP Pro', 'href' => route('superadmin.index')],
    ['label' => 'Registro'],
]">
    <div class="mx-auto max-w-[860px]">
        <div class="font-display text-2xl font-semibold leading-[1.15] tracking-[-0.02em] text-ink">
            Registro de suporte
        </div>
        <p class="mt-2 text-sm leading-relaxed text-body">
            Toda vez que alguém da AKOP entrou em uma organização de cliente, e tudo que
            fez lá dentro. Fica <span class="font-medium text-ink">fora do RLS</span> de
            propósito: é registro nosso, não do cliente — um log que a organização
            visitada pudesse filtrar sumiria exatamente quando importa.
        </p>

        <div class="mt-10">
            <x-section-title>
                @if ($organization)
                    Visitas a {{ $organization->name }}
                @else
                    Visitas
                @endif
            </x-section-title>

            <div class="mt-4 flex flex-wrap items-center gap-3 text-sm text-muted">
                <span>
                    {{ $summary['visits'] }} {{ $summary['visits'] == 1 ? 'visita' : 'visitas' }}
                    · {{ $summary['agents'] }} {{ $summary['agents'] == 1 ? 'pessoa' : 'pessoas' }}
                    @unless ($organization)
                        · {{ $summary['organizations'] }} {{ $summary['organizations'] == 1 ? 'organização' : 'organizações' }}
                    @endunless
                </span>

                @if ($organization)
                    <a href="{{ route('superadmin.audit') }}" class="font-medium text-accent hover:underline">
                        ver todas as organizações
                    </a>
                @endif
            </div>

            {{--
                Right under the totals, because it is what the totals do not say:
                they count what is left, not what happened. Without this line a
                purged period reads as a period nobody visited.
            --}}
            <p class="mt-2 text-xs text-meta">
                Registro mantido por {{ $retentionMonths }} meses. Visitas encerradas antes de
                {{ $retainedSince->format('d/m/Y') }} não constam mais.
            </p>

            @if ($visits->isEmpty())
                {{-- Nothing to act on, so plain text and not a tinted banner. --}}
                <p class="mt-6 text-sm text-muted">
                    @if ($organization)
                        Ninguém entrou nesta organização ainda.
                    @else
                        Nenhuma visita registrada ainda.
                    @endif
                </p>
            @else
                <div class="mt-6">
                    @foreach ($visits as $visit)
                        <x-superadmin.visit :visit="$visit" />
                    @endforeach
                </div>

                <div class="mt-6">
                    {{ $visits->links() }}
                </div>
            @endif

            <p class="mt-6 text-xs leading-relaxed text-meta">
                As alterações mostram <span class="font-medium">quais campos</span> foram enviados,
                nunca o conteúdo deles: esta tabela não é filtrada por organização e é lida por
                gente da AKOP, então guardar valores copiaria dado de cliente — e, na rota errada,
                uma senha — para fora do tenant que é dono dele. O que mudou está no registro do
                próprio cliente, onde ele pertence.
            </p>
        </div>
    </div>
</x-layouts.layout>
