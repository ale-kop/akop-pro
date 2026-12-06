<div id="{{ $slotId }}" class="rounded-card border border-line bg-surface p-card">
    <div class="font-display text-lg font-semibold tracking-[-0.01em] text-ink">Modelos no WABA</div>
    <p class="mt-1 text-sm text-muted">
        Lido de <code class="font-mono text-xs text-body">GET /{waba-id}/message_templates</code> a cada carregamento.
    </p>

    @if ($error)
        <div class="mt-4 rounded-field border border-bad-line bg-bad-soft px-4 py-3 text-sm text-bad">
            Não foi possível ler os modelos: {{ $error }}
        </div>
    @elseif ($templates->isEmpty())
        <div class="mt-4 rounded-field border border-dashed border-line-2 px-4 py-6 text-center text-sm text-faint">
            Nenhum modelo nesta conta ainda.
        </div>
    @else
        <div class="mt-4 flex flex-col gap-2">
            @foreach ($templates as $template)
                <div class="flex flex-wrap items-center gap-2 rounded-field border border-line-2 bg-raised px-4 py-2.5">
                    <span class="font-mono text-sm text-ink">{{ $template['name'] }}</span>

                    <span @class([
                        'inline-flex items-center rounded-field px-2 py-0.5 font-mono text-xs font-bold uppercase tracking-[0.08em]',
                        'bg-good-soft text-good' => ($template['status'] ?? '') === 'APPROVED',
                        'bg-hot-soft text-hot' => ($template['status'] ?? '') === 'PENDING',
                        'bg-bad-soft text-bad' => ($template['status'] ?? '') === 'REJECTED',
                    ])>
                        {{ $template['status'] ?? '—' }}
                    </span>

                    <span class="text-xs text-meta">{{ $template['category'] ?? '' }} · {{ $template['language'] ?? '' }}</span>
                </div>
            @endforeach
        </div>
    @endif
</div>
