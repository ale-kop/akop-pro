<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Itens da agenda que parecem repetidos</title>
    <style>
        body { margin: 0; padding: 0; background-color: #f9fafb; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; }
        .wrapper { max-width: 560px; margin: 40px auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; }
        .header { background: #0a0a0a; padding: 32px; text-align: center; }
        .header h1 { margin: 0; color: #fff; font-size: 20px; font-weight: 700; letter-spacing: -0.3px; }
        .body { padding: 36px 40px; }
        .body p { margin: 0 0 16px; color: #374151; font-size: 15px; line-height: 1.6; }
        .body p.greeting { font-size: 16px; font-weight: 600; color: #111827; }
        .item { margin: 0 0 12px; padding: 16px; background: #f9fafb; border-radius: 8px; }
        .item p { margin: 0 0 4px; font-size: 14px; line-height: 1.5; }
        .item p.who { color: #6b7280; font-size: 13px; }
        .item p.title { color: #111827; font-weight: 600; }
        .item p.repeats { color: #6b7280; font-size: 13px; }
        .item p:last-child { margin: 0; }
        .item a { color: #111827; font-size: 13px; }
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
            <p class="greeting">Olá, {{ Str::of($sellerName)->trim()->explode(' ')->first() }}!</p>

            <p>
                Nos últimos {{ $days }} dias o assistente leu estas conversas de novo e
                achou que {{ count($rows) === 1 ? 'este item já estava' : 'estes itens já estavam' }}
                na sua agenda. {{ count($rows) === 1 ? 'Ele está' : 'Eles estão' }} lá, mas fora
                do resumo das 7h e do calendário até você confirmar.
            </p>

            @foreach ($rows as $row)
                <div class="item">
                    <p class="who">{{ $row['customer'] }} · {{ $row['when'] }}</p>
                    <p class="title">{{ $row['title'] }}</p>
                    <p class="repeats">parece repetir “{{ $row['repeats'] }}”</p>
                    <p><a href="{{ $row['url'] }}">Abrir a agenda do cliente</a></p>
                </div>
            @endforeach

            <p>
                Na agenda do cliente são dois toques: apagar o repetido, ou
                <strong>São diferentes</strong> para separá-lo e devolvê-lo ao resumo.
            </p>
        </div>

        <div class="footer">
            <p>Você só recebe este e-mail quando há algo a confirmar.</p>
        </div>
    </div>
</body>
</html>
