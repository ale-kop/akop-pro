@props(['title' => null, 'description' => null, 'transparentNav' => false])

<!DOCTYPE html>
<html lang="pt-BR" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="description" content="{{ $description ?? 'Você conversa, seu CRM se atualiza: o AKOP Pro é um super agente que acompanha seu WhatsApp, transforma o que ficou combinado em tarefas e negócios, avisa quem está esfriando e monta a proposta já sabendo quem é o cliente.' }}">
    <title>{{ $title ?? config('app.name') . ' — Você conversa, seu CRM se atualiza' }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-white font-m text-m-ink antialiased">

@if ($transparentNav)
    {{-- Nav transparent over the hero, translucent once scrolled (PolicyPilot pattern) --}}
    <header data-ak-marketing-nav data-scrolled="false"
        class="group/nav fixed inset-x-0 top-0 z-40 transition-colors duration-300 data-[scrolled=true]:border-b data-[scrolled=true]:border-slate-100 data-[scrolled=true]:bg-white/80 data-[scrolled=true]:shadow-sm data-[scrolled=true]:backdrop-blur-md data-[scrolled=true]:backdrop-saturate-150">
        <nav class="mx-auto flex max-w-7xl items-center justify-between px-6 py-6 transition-all duration-300 group-data-[scrolled=true]/nav:py-4">
            {{-- Two overlaid versions: the light one lives over the blue hero, the
                 dark one appears when the nav turns white on scroll. --}}
            <a href="{{ route('home') }}" class="relative block w-36 no-underline">
                <img src="{{ asset('img/logo-akop-pro-light.png') }}" alt="AKOP Pro" width="395" height="136"
                    class="w-36 transition-opacity duration-300 group-data-[scrolled=true]/nav:opacity-0">
                <img src="{{ asset('img/logo-akop-pro-dark.png') }}" alt="" aria-hidden="true" width="395" height="136"
                    class="absolute inset-0 w-36 opacity-0 transition-opacity duration-300 group-data-[scrolled=true]/nav:opacity-100">
            </a>
            <ul class="hidden items-center gap-9 text-sm font-medium text-white/90 transition-colors duration-300 group-data-[scrolled=true]/nav:text-m-muted md:flex">
                <li><a class="no-underline hover:text-white group-data-[scrolled=true]/nav:hover:text-m-ink" href="#super-agente">Super agente</a></li>
                <li><a class="no-underline hover:text-white group-data-[scrolled=true]/nav:hover:text-m-ink" href="#funcionalidades">Especialidades</a></li>
                <li><a class="no-underline hover:text-white group-data-[scrolled=true]/nav:hover:text-m-ink" href="#esteira">A esteira</a></li>
                <li><a class="no-underline hover:text-white group-data-[scrolled=true]/nav:hover:text-m-ink" href="#depoimentos">Depoimentos</a></li>
                <li><a class="no-underline hover:text-white group-data-[scrolled=true]/nav:hover:text-m-ink" href="#planos">Planos</a></li>
                <li><a class="no-underline hover:text-white group-data-[scrolled=true]/nav:hover:text-m-ink" href="#faq">FAQ</a></li>
            </ul>
            <div class="flex items-center gap-3">
                <a href="{{ route('login.create') }}" class="hidden text-sm font-semibold text-white/90 no-underline transition-colors duration-300 hover:text-white group-data-[scrolled=true]/nav:text-m-muted group-data-[scrolled=true]/nav:hover:text-m-ink sm:inline">Entrar</a>
                <a href="#waitlist" class="rounded-full border border-white/70 px-5 py-2 text-sm font-semibold text-white no-underline transition hover:bg-white hover:text-m-blue group-data-[scrolled=true]/nav:border-transparent group-data-[scrolled=true]/nav:bg-m-blue group-data-[scrolled=true]/nav:text-white group-data-[scrolled=true]/nav:hover:bg-m-blue-deep">Entrar na lista</a>
            </div>
        </nav>
    </header>
@else
    {{-- Solid header (legal / content pages) --}}
    <header class="sticky top-0 z-40 border-b border-slate-100 bg-white/90 backdrop-blur">
        <nav class="mx-auto flex max-w-7xl items-center justify-between px-6 py-5">
            <a href="{{ route('home') }}" class="no-underline">
                <img src="{{ asset('img/logo-akop-pro-dark.png') }}" alt="AKOP Pro" width="395" height="136" class="w-36">
            </a>
            <div class="flex items-center gap-3">
                <a href="{{ route('login.create') }}" class="hidden text-sm font-semibold text-m-muted no-underline hover:text-m-ink sm:inline">Entrar</a>
                <a href="{{ route('home') }}#waitlist" class="rounded-full bg-m-blue px-5 py-2 text-sm font-semibold text-white no-underline transition hover:bg-m-blue-deep">Entrar na lista</a>
            </div>
        </nav>
    </header>
@endif

<main>
    {{ $slot }}
</main>

{{-- ============ FOOTER ============ --}}
<footer class="border-t border-slate-100 bg-white py-10">
    <div class="mx-auto flex max-w-6xl flex-col items-center justify-between gap-4 px-6 text-sm text-m-muted sm:flex-row">
        <a href="{{ route('home') }}" class="no-underline">
            <img src="{{ asset('img/logo-akop-pro-dark.png') }}" alt="AKOP Pro" width="395" height="136" class="w-28">
        </a>
        <p>© {{ date('Y') }} AKOP Pro. Todos os direitos reservados.</p>
        <div class="flex flex-wrap justify-center gap-5">
            <a href="{{ route('marketing.privacy') }}" class="no-underline hover:text-m-ink">Privacidade</a>
            <a href="{{ route('marketing.terms') }}" class="no-underline hover:text-m-ink">Termos</a>
            <a href="{{ route('marketing.data-deletion') }}" class="no-underline hover:text-m-ink">Exclusão de dados</a>
            <a href="mailto:contato@akop.pro" class="no-underline hover:text-m-ink">Contato</a>
        </div>
    </div>
</footer>

{{-- Toast Container --}}
<x-toast-bar variant="standalone" />

{{-- The waitlist form posts over AJAX, and its refusals open this. --}}
<x-alert-modal />

</body>
</html>
