<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="relative min-h-screen overflow-x-hidden bg-[linear-gradient(180deg,#EAF2FF_0%,#FFFFFF_38%)] font-m text-m-ink antialiased">

<div class="relative flex min-h-screen flex-col items-center justify-center px-4 py-12">

    <a href="{{ route('home') }}" class="mb-8 flex items-center gap-2 no-underline">
        <img src="{{ asset('img/logo-akop-pro-dark.png') }}" class="w-60">
    </a>

    <div class="w-full max-w-sm rounded-2xl border border-slate-100 bg-white p-8 shadow-[0_30px_80px_-20px_rgba(10,40,110,.25)]">
        {{ $slot }}
    </div>

    <a href="{{ route('home') }}" class="mt-6 text-sm text-m-muted no-underline hover:text-m-ink">← Voltar ao site</a>

</div>

<x-alert-modal />

{{-- Toast Container --}}
<x-toast-bar variant="standalone" />

</body>
</html>
