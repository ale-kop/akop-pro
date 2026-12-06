<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $expired ? 'Conexão do WhatsApp expirada' : 'Conexão do WhatsApp expirando' }}</title>
    <style>
        body { margin: 0; padding: 0; background-color: #f9fafb; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; }
        .wrapper { max-width: 560px; margin: 40px auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; }
        .header { background: #0a0a0a; padding: 32px; text-align: center; }
        .header h1 { margin: 0; color: #fff; font-size: 20px; font-weight: 700; letter-spacing: -0.3px; }
        .body { padding: 36px 40px; }
        .body p { margin: 0 0 16px; color: #374151; font-size: 15px; line-height: 1.6; }
        .body p.greeting { font-size: 16px; font-weight: 600; color: #111827; }
        .alert { margin: 0 0 20px; padding: 14px 16px; border-radius: 8px; font-size: 14px; line-height: 1.5; }
        .alert.expired { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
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

            @if ($expired)
                <div class="alert expired">
                    <strong>A conexão do WhatsApp expirou.</strong> As mensagens que você enviar
                    pelo {{ config('app.name') }} não estão saindo.
                </div>

                <p>
                    As mensagens que os seus clientes mandam continuam chegando normalmente — por
                    isso a falha passa despercebida. O que parou foi o envio: quem responder por
                    aqui recebe um aviso de que a conexão precisa ser refeita.
                </p>
            @else
                <div class="alert warning">
                    <strong>A conexão do WhatsApp expira {{ $expiresAt->diffForHumans() }}.</strong>
                    Depois disso, as suas respostas deixam de sair.
                </div>

                <p>
                    Quando isso acontecer, as mensagens dos seus clientes continuarão chegando
                    normalmente e só o envio vai parar — o tipo de falha que costuma demorar a ser
                    percebida. Reconectar agora evita o problema.
                </p>
            @endif

            {{-- A connection is renewed only from the handset whose line it is, so
                 the owner is told to do it and an administrator is told who. --}}
            @if ($reconnectUrl)
                <p>
                    Reconectar leva um minuto e é feito por você, com o seu celular em mãos: o botão
                    abaixo abre a reconexão na sua página inicial do {{ config('app.name') }}. Nenhuma
                    conversa ou contato é perdido.
                </p>
            @else
                @forelse ($lines as $line)
                    <p>
                        @if ($line['owner'])
                            O número <strong>{{ $line['number'] }}</strong> é de
                            <strong>{{ $line['owner'] }}</strong>, e é essa pessoa quem reconecta, pela
                            página inicial dela no {{ config('app.name') }}, com o celular em mãos.
                        @else
                            O número <strong>{{ $line['number'] }}</strong> ainda não tem dono no
                            {{ config('app.name') }}. Quem reconecta é a pessoa que entra com esse
                            celular, pela página inicial dela.
                        @endif
                    </p>
                @empty
                    <p>
                        Quem reconecta é a pessoa que entra no {{ config('app.name') }} com o celular
                        dessa conta, pela página inicial dela.
                    </p>
                @endforelse

                <p>Nenhuma conversa ou contato é perdido.</p>
            @endif

            <div class="meta">
                <p><strong>Conta:</strong> {{ $wabaId }}</p>
                <p><strong>{{ $expired ? 'Expirou em' : 'Expira em' }}:</strong> {{ $expiresAt->format('d/m/Y \à\s H:i') }}</p>
            </div>

            <div class="cta">
                @if ($reconnectUrl)
                    <a href="{{ $reconnectUrl }}">Reconectar o WhatsApp</a>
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
