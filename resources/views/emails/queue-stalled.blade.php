<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>A fila parou</title>
    <style>
        body { margin: 0; padding: 0; background-color: #f9fafb; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; }
        .wrapper { max-width: 560px; margin: 40px auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; }
        .header { background: #0a0a0a; padding: 32px; text-align: center; }
        .header h1 { margin: 0; color: #fff; font-size: 20px; font-weight: 700; letter-spacing: -0.3px; }
        .body { padding: 36px 40px; }
        .body p { margin: 0 0 16px; color: #374151; font-size: 15px; line-height: 1.6; }
        .body ul { margin: 0 0 16px; padding-left: 20px; color: #374151; font-size: 15px; line-height: 1.7; }
        .alert { margin: 0 0 20px; padding: 14px 16px; border-radius: 8px; font-size: 14px; line-height: 1.5; background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
        code { font-family: 'SFMono-Regular', Consolas, monospace; font-size: 13px; background: #f3f4f6; padding: 2px 5px; border-radius: 4px; color: #111827; }
        .meta { margin: 24px 0 0; padding: 16px; background: #f9fafb; border-radius: 8px; }
        .meta p { margin: 0 0 6px; font-size: 13px; color: #6b7280; }
        .meta p:last-child { margin: 0; }
        .meta strong { color: #111827; }
        .footer { padding: 20px 40px; border-top: 1px solid #f3f4f6; text-align: center; }
        .footer p { margin: 0; color: #9ca3af; font-size: 12px; }
    </style>
</head>
<body>
    <div class="wrapper">
        <div class="header">
            <h1>{{ config('app.name') }}</h1>
        </div>

        <div class="body">
            <div class="alert">
                <strong>Nenhum worker da fila deu sinal nos últimos {{ $staleMinutes }} minutos.</strong>
                O processo que roda <code>queue:work</code> provavelmente caiu.
            </div>

            <p>
                O aplicativo está de pé — este aviso saiu de uma requisição normal de alguém
                usando o produto. O que parou é a fila, e enquanto ela estiver parada os jobs
                continuam entrando e ninguém os retira:
            </p>

            <ul>
                <li>a leitura da conversa fica em <code>pending</code> na tela,
                    e o cliente vê a página aguardando um resultado que não vem;</li>
                <li>mensagens recebidas no WhatsApp param de virar cliente e interação;</li>
                <li>transcrição de áudio e anexos ficam retidos;</li>
                <li>todo e-mail do produto fica na fila, sem sair.</li>
            </ul>

            <p>
                Nada disso gera erro: um job que falha aparece no Flare, um worker que não está
                rodando não levanta exceção nenhuma. É exatamente por isso que este aviso existe.
            </p>

            <p>
                No servidor: <code>supervisorctl status akop-pro:*</code> e, se estiver de pé,
                <code>php artisan queue:failed</code> e o log em
                <code>storage/logs/queue-worker.log</code>.
            </p>

            <div class="meta">
                <p><strong>Ambiente:</strong> {{ $environment }}</p>
                <p><strong>Último sinal:</strong>
                    @if ($lastBeatAt)
                        {{ $lastBeatAt->format('d/m/Y \à\s H:i') }} ({{ $lastBeatAt->diffForHumans() }})
                    @else
                        nenhum registrado
                    @endif
                </p>
            </div>
        </div>

        <div class="footer">
            <p>© {{ date('Y') }} {{ config('app.name') }}. Aviso automático.</p>
        </div>
    </div>
</body>
</html>
