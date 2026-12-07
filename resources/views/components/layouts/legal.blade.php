@props(['title'])

{{-- Privacy policy, terms and data deletion: public documents Meta links to. --}}
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    @vite(['resources/css/app.css'])
</head>
<body class="bg-white font-m text-m-ink antialiased">

<header class="sticky top-0 z-40 border-b border-slate-100 bg-white/90 backdrop-blur">
    <nav class="mx-auto flex max-w-7xl items-center justify-between px-6 py-5">
        <a href="{{ route('home') }}" class="no-underline">
            <img src="{{ asset('img/logo-akop-pro-dark.png') }}" alt="AKOP Pro" width="395" height="136" class="w-36">
        </a>
        <a href="{{ route('login.create') }}" class="rounded-full bg-m-blue px-5 py-2 text-sm font-semibold text-white no-underline transition hover:bg-m-blue-deep">Entrar</a>
    </nav>
</header>

<main>
    {{ $slot }}
</main>

<footer class="border-t border-slate-100 bg-white py-10">
    <div class="mx-auto flex max-w-6xl flex-col items-center justify-between gap-4 px-6 text-sm text-m-muted sm:flex-row">
        <p>© {{ date('Y') }} AKOP Pro. Todos os direitos reservados.</p>
        <x-legal-links />
    </div>
</footer>

</body>
</html>
