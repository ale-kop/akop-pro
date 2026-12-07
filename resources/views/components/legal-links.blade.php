{{-- The way to the legal pages, in the footer of every page a visitor sees. --}}
<nav {{ $attributes->merge(['class' => 'flex flex-wrap justify-center gap-5 text-sm text-m-muted']) }} aria-label="Documentos legais">
    <a href="{{ route('legal.privacy') }}" class="no-underline hover:text-m-ink">Privacidade</a>
    <a href="{{ route('legal.terms') }}" class="no-underline hover:text-m-ink">Termos</a>
    <a href="{{ route('legal.data-deletion') }}" class="no-underline hover:text-m-ink">Exclusão de dados</a>
    <a href="mailto:contato@akop.pro" class="no-underline hover:text-m-ink">Contato</a>
</nav>
