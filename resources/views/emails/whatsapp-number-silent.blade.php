<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Número do WhatsApp sem atividade</title>
    <style>
        body { margin: 0; padding: 0; background-color: #f9fafb; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; }
        .wrapper { max-width: 560px; margin: 40px auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; }
        .header { background: #0a0a0a; padding: 32px; text-align: center; }
        .header h1 { margin: 0; color: #fff; font-size: 20px; font-weight: 700; letter-spacing: -0.3px; }
        .body { padding: 36px 40px; }
        .body p { margin: 0 0 16px; color: #374151; font-size: 15px; line-height: 1.6; }
        .body p.greeting { font-size: 16px; font-weight: 600; color: #111827; }
        .alert { margin: 0 0 20px; padding: 14px 16px; border-radius: 8px; font-size: 14px; line-height: 1.5; }
        .alert.warning { background: #fffbeb; border: 1px solid #fde68a; color: #92400e; }
        .meta { margin: 20px 0 0; padding: 16px; background: #f9fafb; border-radius: 8px; }
        .meta p { margin: 0 0 6px; font-size: 13px; color: #6b7280; }
        .meta p:last-child { margin: 0; }
        .meta strong { color: #111827; }
        .cta { display: block; margin: 28px 0 0; text-align: center; }
        .cta a { display: inline-block; background: #0a0a0a; color: #fff; text-decoration: none; font-size: 14px; font-weight: 600; padding: 12px 28px; border-radius: 8px; }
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
            <p class="greeting">Olá, {{ $recipientName ?? $organizationName }}!</p>

            <div class="alert warning">
                <strong>O número {{ $numberLabel }} está sem nenhuma atividade há mais de {{ $silentDays }} dias.</strong>
                A conexão pode ter caído.
            </div>

            <p>
                A causa mais comum é o aplicativo do WhatsApp Business não ter sido aberto no
                celular recentemente — a Meta exige isso pelo menos a cada 14 dias para manter a
                conexão Business ativa, mesmo quando o acesso continua válido. Quando isso
                acontece, as mensagens dos seus clientes simplesmente param de chegar, sem nenhum
                aviso de erro.
            </p>

            {{-- Only the phone's holder can fix it, so the owner is told to and an
                 administrator is told who. --}}
            @if ($reconnectUrl)
                <p>
                    Abra o WhatsApp Business no seu celular. Se a conexão já tiver caído, o botão
                    abaixo abre a reconexão na sua página inicial do {{ config('app.name') }}. Nenhuma
                    conversa ou contato é perdido ao reconectar.
                </p>
            @elseif ($ownerName)
                <p>
                    Este número é de <strong>{{ $ownerName }}</strong>, e é essa pessoa quem resolve,
                    com o celular em mãos: abrindo o WhatsApp Business ou, se a conexão já tiver caído,
                    reconectando pela página inicial dela. Nenhuma conversa ou contato é perdido.
                </p>
            @else
                <p>
                    Este número ainda não tem dono no {{ config('app.name') }}. Quem resolve é a pessoa
                    que está com o celular: abrindo o WhatsApp Business ou, se a conexão já tiver
                    caído, reconectando pela página inicial dela. Nenhuma conversa ou contato é perdido.
                </p>
            @endif

            <div class="meta">
                <p><strong>Número:</strong> {{ $numberLabel }}</p>
                <p><strong>Última atividade:</strong> {{ $lastEventAt->format('d/m/Y \à\s H:i') }} ({{ $lastEventAt->diffForHumans() }})</p>
            </div>

            <div class="cta">
                @if ($reconnectUrl)
                    <a href="{{ $reconnectUrl }}">Abrir a conexão do WhatsApp</a>
                @else
                    <a href="{{ route('organization.index') }}#organization-whatsapp">Ver os números da equipe</a>
                @endif
            </div>
        </div>

        <div class="footer">
            <p>© {{ date('Y') }} {{ config('app.name') }}. Todos os direitos reservados.</p>
        </div>
    </div>
</body>
</html>
