@props(['month', 'monthLabel'])

{{--
    The period picker, as three links and no JavaScript.

    "Mês seguinte" is deliberately absent once the month shown is the current
    one: usage is an event, so a future month is not an empty month — it is a
    month that has not happened. A link that always led somewhere would invite
    reading "US$ 0,00" as a finding.
--}}
<div class="mt-4 flex items-center gap-4 text-sm">
    <a
        href="{{ request()->fullUrlWithQuery(['mes' => $month->copy()->subMonth()->format('Y-m')]) }}"
        class="flex items-center gap-1 text-muted transition-colors hover:text-ink"
    >
        <x-heroicon-o-chevron-left class="size-icon-xs" />
        <span>{{ $month->copy()->subMonth()->locale('pt_BR')->isoFormat('MMM/YY') }}</span>
    </a>

    <span class="font-medium capitalize text-ink">{{ $monthLabel }}</span>

    @if ($month->copy()->addMonth()->lte(now()))
        <a
            href="{{ request()->fullUrlWithQuery(['mes' => $month->copy()->addMonth()->format('Y-m')]) }}"
            class="flex items-center gap-1 text-muted transition-colors hover:text-ink"
        >
            <span>{{ $month->copy()->addMonth()->locale('pt_BR')->isoFormat('MMM/YY') }}</span>
            <x-heroicon-o-chevron-right class="size-icon-xs" />
        </a>
    @endif
</div>
