<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Números duplicados encontrados</title>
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
            <h1>{{ config('app.name') }}</h1>
        </div>

        <div class="body">
            @if ($blocking !== [])
                <div class="alert error">
                    <strong>Um mesmo número aparece duas vezes com a mesma grafia.</strong>
                    Isso não deveria ser possível: o índice único em
                    <code>customers (organization_id, whatsapp_number)</code> recusa esse par.
                    Verifique se o índice ainda existe no banco.
                </div>
            @else
                <div class="alert warning">
                    <strong>Uma linha de telefone está em mais de um registro.</strong>
                    O índice único não pega este caso — as duas grafias brasileiras são
                    strings diferentes para o Postgres, então os registros convivem.
                </div>
            @endif

            <p>
                A verificação semanal encontrou o que segue. Ela só envia e-mail quando há algo
                para ver: se esta mensagem chegou, alguma coisa passou pela busca por variantes
                em <code>RecordWhatsAppEvent</code> ou <code>RecordOutboundMessage</code> e criou
                um segundo registro para a mesma pessoa.
            </p>

            @if ($blocking !== [])
                <h2>Clientes — mesma grafia repetida</h2>

                @foreach ($blocking as $row)
                    <div class="row">
                        <p><strong>Número:</strong> {{ $row['line'] }}</p>
                        <p><strong>Organização:</strong> {{ $row['organization'] }}</p>
                        <p><strong>Registros:</strong> {{ $row['records'] }}</p>
                    </div>
                @endforeach
            @endif

            @if ($split !== [])
                <h2>Clientes — uma linha em duas grafias</h2>

                @foreach ($split as $row)
                    <div class="row">
                        <p><strong>Linha:</strong> {{ $row['line'] }}</p>
                        <p><strong>Grafias:</strong> {{ $row['spellings'] }}</p>
                        <p><strong>Organização:</strong> {{ $row['organization'] }}</p>
                        <p><strong>Registros:</strong> {{ $row['records'] }}</p>
                    </div>
                @endforeach
            @endif

            @if ($sellers !== [])
                <h2>Vendedores — um aparelho pareado mais de uma vez</h2>

                @foreach ($sellers as $row)
                    <div class="row">
                        <p><strong>Linha:</strong> {{ $row['line'] }}</p>
                        <p><strong>Grafias:</strong> {{ $row['spellings'] }}</p>
                        <p><strong>Organizações:</strong> {{ $row['organization'] }}</p>
                        <p><strong>Registros:</strong> {{ $row['records'] }}</p>
                    </div>
                @endforeach
            @endif

            <p>
                O relatório completo sai de <code>php artisan akop:phone-duplicates</code>,
                rodado no servidor. Ele lê pela conexão do dono do banco, então mostra todas as
                organizações — e é por isso que os registros acima aparecem por id, e não por
                nome.
            </p>

            <div class="meta">
                <p><strong>Ambiente:</strong> {{ $environment }}</p>
                <p><strong>Banco:</strong> {{ $database }}</p>
                <p><strong>Clientes com número:</strong> {{ $scanned }}</p>
            </div>
        </div>

        <div class="footer">
            <p>© {{ date('Y') }} {{ config('app.name') }}. Verificação semanal automática.</p>
        </div>
    </div>
</body>
</html>
