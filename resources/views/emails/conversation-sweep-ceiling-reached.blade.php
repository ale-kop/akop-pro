<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Teto dos resumos atingido</title>
    <style>
        body { margin: 0; padding: 0; background-color: #f9fafb; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; }
        .wrapper { max-width: 560px; margin: 40px auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; }
        .header { background: #0a0a0a; padding: 32px; text-align: center; }
        .header h1 { margin: 0; color: #fff; font-size: 20px; font-weight: 700; letter-spacing: -0.3px; }
        .body { padding: 36px 40px; }
        .body p { margin: 0 0 16px; color: #374151; font-size: 15px; line-height: 1.6; }
        .body h2 { margin: 28px 0 12px; font-size: 14px; font-weight: 700; color: #111827; }
        .alert { margin: 0 0 20px; padding: 14px 16px; border-radius: 8px; font-size: 14px; line-height: 1.5; }
        .alert.warning { background: #fffbeb; border: 1px solid #fde68a; color: #92400e; }
        .alert.error { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
        .row { margin: 0 0 8px; padding: 12px 14px; background: #f9fafb; border-radius: 8px; }
        .row p { margin: 0 0 4px; font-size: 13px; color: #6b7280; }
        .row p:last-child { margin: 0; }
        .row strong { color: #111827; }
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
            <h1>Teto dos resumos atingido</h1>
        </div>
        <div class="body">
            <p>A organização <strong>{{ $organizationId }}</strong> gastou <strong>US$ {{ $spent }}</strong> em resumos de conversa em {{ $month }}. O teto mensal é US$ {{ $ceiling }}.</p>

            <div class="alert warning">
                A varredura de hora em hora parou para essa organização até o fim do mês.
            </div>

            <p>Os resumos disparados por mensagens novas continuam normalmente, e tarefas, avisos e "O que fazer agora" não mudam. O que fica para trás é o resumo das conversas paradas, que volta sozinho no dia 1º.</p>

            <p>Para continuar neste mês, aumente <code>akop.usage.conversation_sweep_ceiling_usd</code>. Este aviso é enviado uma vez por organização a cada mês.</p>

            <div class="meta">
                <p><strong>Ambiente:</strong> {{ $environment }}</p>
            </div>
        </div>
        <div class="footer">
            <p>AKOP Pro</p>
        </div>
    </div>
</body>
</html>
