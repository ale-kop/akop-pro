@props(['visit'])

{{--
    One visit: a header saying who was inside and for how long, and beneath it
    only what happened in between — entering and leaving are already the two
    ends of the header, so repeating them as steps would double the length of
    every block to say nothing.

    Rows sit directly on the page, separated by a rule, like every other list in
    this app. No card around a visit: a wall of bordered boxes is exactly what
    makes a long log unreadable.
--}}
<div class="border-t border-line py-4">
    <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
        <div class="text-sm font-medium text-ink">{{ $visit->actor() }}</div>

        <div class="text-sm text-body">
            em <span class="font-medium">{{ $visit->organizationName() }}</span>
        </div>

        <div class="text-xs text-muted">
            {{ $visit->startedAt()->format('d/m/Y H:i') }}
            @if ($visit->minutes() > 0)
                · {{ $visit->minutes() }} min
            @endif
        </div>
    </div>

    <div class="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs">
        @if ($visit->unlockedWrites())
            <span class="rounded-full bg-hot-soft px-2 py-0.5 font-medium text-hot">Edição liberada</span>
        @else
            <span class="rounded-full bg-raised px-2 py-0.5 font-medium text-muted">Somente leitura</span>
        @endif

        @if ($visit->changes() > 0)
            <span class="rounded-full bg-accent-soft px-2 py-0.5 font-medium text-accent">
                {{ $visit->changes() }} {{ $visit->changes() == 1 ? 'alteração' : 'alterações' }}
            </span>
        @endif

        @if ($visit->refusals() > 0)
            <span class="rounded-full bg-bad-soft px-2 py-0.5 font-medium text-bad">
                {{ $visit->refusals() }} {{ $visit->refusals() == 1 ? 'recusa' : 'recusas' }}
            </span>
        @endif

        @if ($visit->wasLeftOpen())
            {{-- Not missing data: nobody pressed "Sair", so what ended the
                 visit was the time-box. Worth seeing on its own — closing the
                 tab leaves a live session on a shared machine. --}}
            <span class="rounded-full bg-raised px-2 py-0.5 font-medium text-meta" title="Ninguém saiu: a visita terminou pelo prazo">
                Encerrada pelo prazo
            </span>
        @endif
    </div>

    @if ($visit->steps()->isNotEmpty())
        <div class="mt-3 border-l-2 border-line pl-3">
            @foreach ($visit->steps() as $step)
                <div class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5 py-1 text-xs">
                    <span class="tabular-nums text-faint">{{ $step->created_at->format('H:i') }}</span>

                    <span class="font-medium {{ $step->action->toneClasses() }}">{{ $step->action->label() }}</span>

                    @if ($step->route_name)
                        <span class="font-mono text-meta">{{ $step->method }} {{ $step->route_name }}</span>
                    @endif

                    @if ($step->status)
                        <span class="tabular-nums {{ $step->status >= 400 ? 'text-bad' : 'text-faint' }}">{{ $step->status }}</span>
                    @endif

                    @if (filled($step->payload_keys))
                        {{-- Field names and never their contents: the table is
                             unfiltered and read by AKOP staff, so a value here
                             would be a customer's data copied out of the tenant
                             that owns it. --}}
                        <span class="text-meta">campos: {{ implode(', ', $step->payload_keys) }}</span>
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</div>
