<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>A referência da conexão direta mudou</title>
    <style>
        body { margin: 0; padding: 0; background-color: #f9fafb; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; }
        .wrapper { max-width: 560px; margin: 40px auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; }
        .header { background: #0a0a0a; padding: 32px; text-align: center; }
        .header h1 { margin: 0; color: #fff; font-size: 20px; font-weight: 700; letter-spacing: -0.3px; }
        .body { padding: 36px 40px; }
        .body p { margin: 0 0 16px; color: #374151; font-size: 15px; line-height: 1.6; }
        .body h2 { margin: 28px 0 12px; font-size: 14px; font-weight: 700; color: #111827; }
        .row { margin: 0 0 8px; padding: 10px 14px; background: #f9fafb; border-radius: 8px; font-size: 13px; color: #374151; }
        code { font-family: 'SFMono-Regular', Consolas, monospace; font-size: 13px; background: #f3f4f6; padding: 2px 5px; border-radius: 4px; color: #111827; }
        a { color: #2563eb; }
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
            <p>
                O <strong>{{ $repo }}</strong> tem {{ $commits }} {{ $commits === 1 ? 'commit' : 'commits' }} desde
                <code>{{ $pinned }}</code>, o ponto de onde o código da conexão direta foi lido.
                Leia o que mudou nos arquivos abaixo, ajuste o nosso cliente se for o caso, rode o checklist ao vivo
                e mova <code>akop.direct.upstream.pinned</code>. Este aviso volta toda semana até lá.
            </p>

            @if ($files !== [])
                <h2>Arquivos que lemos e que mudaram</h2>
                @foreach ($files as $file)
                    <div class="row"><code>{{ $file }}</code></div>
                @endforeach
            @endif

            @if ($stale !== [])
                <h2>Caminhos vigiados que não existem mais</h2>
                <p>Nada sob eles é vigiado. Encontre para onde foram e atualize <code>akop.direct.upstream.paths</code>.</p>
                @foreach ($stale as $path)
                    <div class="row"><code>{{ $path }}</code></div>
                @endforeach
            @endif

            @if ($releases !== [])
                <h2>Versões publicadas</h2>
                @foreach ($releases as $release)
                    <div class="row"><a href="{{ $release['url'] }}">{{ $release['tag'] }}</a> · {{ $release['at'] }}</div>
                @endforeach
            @endif

            <p><a href="{{ $compareUrl }}">Ver a comparação completa no GitHub</a></p>
        </div>

        <div class="footer">
            <p>Enviado por akop:protocol-upstream, só quando há algo a ler.</p>
        </div>
    </div>
</body>
</html>
