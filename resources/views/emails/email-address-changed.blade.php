<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>O e-mail da sua conta mudou</title>
    <style>
        body { margin: 0; padding: 0; background-color: #f9fafb; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; }
        .wrapper { max-width: 560px; margin: 40px auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; }
        .header { background: #0a0a0a; padding: 32px; text-align: center; }
        .header h1 { margin: 0; color: #fff; font-size: 20px; font-weight: 700; letter-spacing: -0.3px; }
        .body { padding: 36px 40px; }
        .body p { margin: 0 0 16px; color: #374151; font-size: 15px; line-height: 1.6; }
        .body p.greeting { font-size: 16px; font-weight: 600; color: #111827; }
        .note { margin: 24px 0 0; color: #6b7280; font-size: 13px; line-height: 1.6; }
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
            <p class="greeting">Olá, {{ $name }}!</p>
            <p>
                @if ($newAddress)
                    O e-mail da sua conta no {{ config('app.name') }} foi trocado de
                    <strong>{{ $previousAddress }}</strong> para <strong>{{ $newAddress }}</strong>.
                @else
                    O e-mail <strong>{{ $previousAddress }}</strong> foi retirado da sua conta no
                    {{ config('app.name') }}.
                @endif
            </p>
            <p>
                Este endereço deixa de receber a recuperação de senha e os avisos da conta.
            </p>
            <p class="note">
                Foi você? Então está tudo certo, pode ignorar esta mensagem.
            </p>
            <p class="note">
                Não reconhece a troca? Entre no {{ config('app.name') }}, use
                <strong>Sair dos outros dispositivos</strong> em Sua conta e coloque o seu e-mail de volta.
            </p>
        </div>

        <div class="footer">
            <p>© {{ date('Y') }} {{ config('app.name') }}. Todos os direitos reservados.</p>
        </div>
    </div>
</body>
</html>
