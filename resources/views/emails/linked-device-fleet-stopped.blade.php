<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>A conexão direta parou todos os aparelhos</title>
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
                <strong>O sidecar parou todas as sessões da conexão direta.</strong>
                Motivo registrado: <code>{{ $reason ?? 'não informado' }}</code>.
            </div>

            <p>Uma parada da frota é a resposta a um sinal de bloqueio, e enquanto ela durar:</p>

            <ul>
                <li>nenhum WhatsApp conectado pela conexão direta está sendo lido;</li>
                <li>ninguém consegue conectar um WhatsApp novo — a tela de configuração diz que a conexão está pausada;</li>
                <li>as sessões paradas voltam, uma de cada vez, quando a parada for liberada.</li>
            </ul>

            <p>
                Ela não se libera sozinha. Antes, entenda o motivo: o log em
                <code>/var/log/akop-pro-direct.log</code> e <code>php artisan direct:status</code>.
                Para liberar: <code>php artisan direct:resume-fleet</code>.
            </p>

            <div class="meta">
                <p><strong>Ambiente:</strong> {{ $environment }}</p>
            </div>
        </div>

        <div class="footer">
            <p>© {{ date('Y') }} {{ config('app.name') }}. Aviso automático.</p>
        </div>
    </div>
</body>
</html>
