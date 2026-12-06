@php
    use App\Support\Usage\WhatsAppPricing;

    $serviceBilledFrom = \Illuminate\Support\Carbon::parse(
        WhatsAppPricing::SERVICE_MESSAGES_BILLED_FROM,
    )->format('d/m/Y');
@endphp
@php
    // Micros to a readable figure, in the currency each amount was charged in.
    // Division lives in `Money` rather than on the DTO on purpose:
    // `WeeklyFigures` deliberately offers no arithmetic across the two money
    // columns, and a helper that formats one of them is a step towards a helper
    // that adds them.
    $money = fn (array $byCurrency) => \App\Support\Usage\Money::each($byCurrency);
@endphp
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>AKOP Pro — resumo da semana</title>
    <style>
        body { margin: 0; padding: 0; background-color: #f9fafb; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; }
        .wrapper { max-width: 560px; margin: 40px auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; }
        .header { background: #0a0a0a; padding: 32px; text-align: center; }
        .header h1 { margin: 0; color: #fff; font-size: 20px; font-weight: 700; letter-spacing: -0.3px; }
        .header p { margin: 6px 0 0; color: #9ca3af; font-size: 13px; }
        .body { padding: 32px 40px; }
        .body p { margin: 0 0 16px; color: #374151; font-size: 15px; line-height: 1.6; }
        .alert { margin: 0 0 22px; padding: 14px 16px; border-radius: 8px; font-size: 14px; line-height: 1.5; background: #fffbeb; border: 1px solid #fde68a; color: #92400e; }
        h2 { margin: 26px 0 10px; font-size: 12px; letter-spacing: 0.08em; text-transform: uppercase; color: #6b7280; font-weight: 700; }
        h2:first-of-type { margin-top: 0; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: 7px 0; font-size: 14px; color: #374151; border-bottom: 1px solid #f3f4f6; }
        td.n { text-align: right; font-variant-numeric: tabular-nums; color: #111827; font-weight: 600; white-space: nowrap; }
        tr:last-child td { border-bottom: 0; }
        .quiet { color: #9ca3af; font-weight: 400; }
        code { font-family: 'SFMono-Regular', Consolas, monospace; font-size: 13px; background: #f3f4f6; padding: 2px 5px; border-radius: 4px; color: #111827; }
        .note { margin: 24px 0 0; padding: 14px 16px; background: #f9fafb; border-radius: 8px; }
        .note p { margin: 0; font-size: 13px; color: #6b7280; line-height: 1.6; }
        .footer { padding: 20px 40px; border-top: 1px solid #f3f4f6; text-align: center; }
        .footer p { margin: 0; color: #9ca3af; font-size: 12px; }
    </style>
</head>
<body>
    <div class="wrapper">
        <div class="header">
            <h1>{{ config('app.name') }}</h1>
            <p>{{ $figures->from->format('d/m/Y') }} — {{ $figures->to->format('d/m/Y') }} · {{ $environment }}</p>
        </div>

        <div class="body">
            @if ($figures->needsAttention())
                <div class="alert">
                    <strong>Esta semana tem algo para olhar.</strong>
                    O que está marcado abaixo saiu do esperado — o resto é rotina.
                </div>
            @endif

            {{-- The only dated item this digest carries, and the reason it is
                 here rather than in a comment: the price must not be written
                 ahead of the day, so what is left is making sure somebody is
                 standing there when it arrives. --}}
            @if ($figures->serviceRepricingDays !== null)
                <div class="alert">
                    @if ($figures->serviceIsUnderMetered())
                        <strong>As respostas livres estão sendo medidas a zero.</strong>
                        O Meta cobra mensagens de atendimento desde {{ $serviceBilledFrom }} e
                        <code>akop.usage.whatsapp_prices.service</code> continua <code>0.0000</code>
                        — cada resposta do assistente entra no relatório sem custo. Confira a
                        tarifa vigente, escreva o valor e suba <code>akop.usage.version</code>.
                    @else
                        <strong>Faltam {{ $figures->serviceRepricingDays }} dia(s) para o Meta
                            cobrar mensagens de atendimento.</strong>
                        A partir de {{ $serviceBilledFrom }} toda resposta livre passa a custar a
                        tarifa de utilidade. No dia: escreva a tarifa em
                        <code>akop.usage.whatsapp_prices.service</code> e suba
                        <code>akop.usage.version</code>. Antes dele, não — um preço que ainda não
                        é cobrado superestima todo mês até lá.
                    @endif
                </div>
            @endif

            <h2>Uso e custo</h2>
            <table>
                {{-- The two columns are never added together: one is what AKOP
                     owes its providers, the other what customers owe Meta
                     through their own WABAs. A single total is nobody's
                     invoice. --}}
                <tr>
                    <td>AKOP paga (modelos + assistente)</td>
                    <td class="n">{{ $money($figures->akopCost) }}</td>
                </tr>
                <tr>
                    <td>Organizações pagam (WABA própria)</td>
                    <td class="n">{{ $money($figures->orgCost) }}</td>
                </tr>
                <tr>
                    <td>Eventos cobráveis</td>
                    <td class="n">{{ number_format($figures->events, 0, ',', '.') }}</td>
                </tr>
                @if ($figures->unpriced > 0)
                    <tr>
                        <td>Sem preço na tabela</td>
                        <td class="n">⚠ {{ number_format($figures->unpriced, 0, ',', '.') }}</td>
                    </tr>
                @endif
            </table>

            {{-- What each AI feature is set to run on, and what it did. The model
                 is the configured one, not read off the calls — see
                 `AiFeatureWeek`. A feature at zero calls stays listed: that row
                 is the answer to "is it still running". --}}
            @if ($figures->aiFeatures)
                <h2>Modelos de IA</h2>
                <table>
                    @foreach ($figures->aiFeatures as $ai)
                        <tr>
                            <td>
                                {{ $ai->feature->label() }}<br>
                                <span class="quiet"><code>{{ $ai->model ?? '—' }}</code>@if ($ai->effort) · esforço {{ $ai->effort }}@endif · configurado</span>
                            </td>
                            <td class="n">
                                {{ number_format($ai->calls, 0, ',', '.') }} {{ $ai->calls === 1 ? 'chamada' : 'chamadas' }}<br>
                                <span class="quiet">{{ $money(['USD' => $ai->costMicros]) }}</span>
                                @if ($ai->unpriced > 0)
                                    <br>⚠ {{ $ai->unpriced }} sem preço
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </table>
            @endif

            {{-- The scan's answer against what PHP kept. Only the highlights
                 ratio is judged: a highlight survives only if its quote is in
                 the message word for word, while tasks and promises also lose
                 items to the cap of 3. See `ScanTally`. --}}
            @if ($figures->scanFrom)
                @php($current = $figures->currentScan())
                <h2>Varredura de conversas</h2>
                <p class="quiet" style="font-size: 13px; margin: 0 0 8px;">
                    {{ $figures->scanFrom->format('d/m') }} a {{ $figures->scanTo->copy()->subDay()->format('d/m') }}, dias inteiros ·
                    configurado: <code>{{ $figures->scanModel }}</code>@if ($figures->scanEffort) · esforço {{ $figures->scanEffort }}@endif
                </p>

                @if ($current?->losesQuotes())
                    <div class="alert">
                        <strong>A varredura está perdendo destaques.</strong>
                        Só {{ round($current->ratio('highlights') * 100) }}% dos destaques propostos
                        citam a mensagem palavra por palavra (o mínimo é {{ round(\App\Support\Digest\ScanTally::MIN_KEPT_RATIO * 100) }}%).
                        Suba <code>PENDING_REQUEST_AI_EFFORT</code> um nível no <code>.env</code> de produção
                        (hoje: <code>{{ $figures->scanEffort ?? 'nenhum' }}</code>) e faça o deploy.
                    </div>
                @endif

                <table>
                    @forelse ($figures->scanTallies as $tally)
                        <tr>
                            <td colspan="2">
                                <code>{{ $tally->model }}</code>@if ($tally->effort) · esforço {{ $tally->effort }}@endif
                                <span class="quiet">· {{ $tally->scans }} {{ $tally->scans === 1 ? 'leitura' : 'leituras' }}@if ($tally !== $current) · configuração anterior @endif</span>
                            </td>
                        </tr>
                        @foreach (\App\Support\Digest\ScanTallies::LISTS as $list)
                            @php($ratio = $tally->ratio($list))
                            <tr>
                                <td>{{ ['pending' => 'Pendências', 'promises' => 'Promessas', 'highlights' => 'Destaques'][$list] }} mantidos / propostos</td>
                                <td class="n">
                                    @if ($list === 'highlights' && $tally === $current && $tally->losesQuotes())⚠ @endif
                                    {{ $tally->kept[$list] }} / {{ $tally->proposed[$list] }}
                                    @if ($ratio !== null)
                                        <span class="quiet">({{ round($ratio * 100) }}%)</span>
                                    @endif
                                    @if ($list === 'highlights' && $tally->proposed[$list] > 0 && ! $tally->enoughToJudge())
                                        <br><span class="quiet">poucos dados</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    @empty
                        <tr><td colspan="2" class="quiet">Nenhuma leitura nesses dias.</td></tr>
                    @endforelse
                    <tr>
                        <td>Chamadas ao modelo</td>
                        <td class="n">{{ $figures->scanCalls }}</td>
                    </tr>
                    @if ($figures->unreadScans() > 0)
                        <tr>
                            <td>Respostas que não puderam ser lidas<br><span class="quiet">recusa ou JSON inválido — detalhes no Flare</span></td>
                            <td class="n">{{ $figures->unreadScans() }}</td>
                        </tr>
                    @endif
                </table>
            @endif

            <h2>Organizações</h2>
            <table>
                <tr><td>Total</td><td class="n">{{ $figures->organizations }}</td></tr>
                <tr><td>Ativas na semana</td><td class="n">{{ $figures->activeOrganizations }}</td></tr>
                <tr><td>Novas na semana</td><td class="n">{{ $figures->newOrganizations }}</td></tr>
            </table>

            <h2>Suporte</h2>
            <table>
                <tr><td>Visitas</td><td class="n">{{ $figures->supportVisits }}</td></tr>
                <tr><td>Com escrita liberada</td><td class="n">{{ $figures->supportVisitsWithWrites }}</td></tr>
            </table>

            <h2>Falhas e integridade</h2>
            <table>
                <tr>
                    <td>Jobs que falharam na semana</td>
                    <td class="n">{{ $figures->failedJobsThisWeek > 0 ? '⚠ ' : '' }}{{ $figures->failedJobsThisWeek }}</td>
                </tr>
                <tr>
                    <td>Ainda em <code>failed_jobs</code></td>
                    <td class="n">{{ $figures->failedJobsTotal }}</td>
                </tr>
                {{-- Kept apart because they are different problems: one blocks
                     the unique index, the other means the index is fine and two
                     records need merging. --}}
                <tr>
                    <td>Clientes duplicados (mesma grafia)</td>
                    <td class="n">{{ $figures->blockingDuplicates > 0 ? '⚠ ' : '' }}{{ $figures->blockingDuplicates }}</td>
                </tr>
                <tr>
                    <td>Clientes com a linha dividida em duas grafias</td>
                    <td class="n">{{ $figures->splitDuplicates > 0 ? '⚠ ' : '' }}{{ $figures->splitDuplicates }}</td>
                </tr>
                <tr>
                    <td>Vendedores com o mesmo aparelho</td>
                    <td class="n">{{ $figures->sellerDuplicates > 0 ? '⚠ ' : '' }}{{ $figures->sellerDuplicates }}</td>
                </tr>
            </table>

            <div class="note">
                <p>
                    Este resumo chega toda semana, com ou sem novidade — diferente dos avisos
                    de token, duplicata e agendador parado, que só escrevem quando encontram
                    algo. Ele existe para dar linha de base, e uma linha de base sem as semanas
                    calmas não é uma linha de base. Se ele deixar de ser lido, o problema é
                    ele, não o leitor: a caixa é a mesma dos alertas de parada.
                </p>
            </div>
        </div>

        <div class="footer">
            <p>© {{ date('Y') }} {{ config('app.name') }}. Resumo automático semanal.</p>
        </div>
    </div>
</body>
</html>
