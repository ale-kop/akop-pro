@php use App\Support\Superadmin\SupportSession; @endphp

@if (SupportSession::isActive())
    {{--
        Fixed to the bottom, not the top, and not because of taste: the header
        is `fixed top-0` and the layout's frame compensates with a hard
        `pt-[60px]`, so a band inserted above it would have to be subtracted
        from that number too. The bottom edge is free, and a bar there is just as
        impossible to miss.

        `bg-hot` is the design system's "atenção" token at full strength rather
        than as a soft fill — this is the one state in the app where somebody
        being unsure whose data they are looking at is the actual danger, so it
        is the one place a solid fill of a semantic colour is earned.

        Every colour here is an opaque token, never an opacity of one. A bar
        that is 90% anything is a bar the background wash shows through, and
        the wash is user-chosen: it would be legible against one and nearly
        invisible against another.
    --}}
    <div class="fixed inset-x-0 bottom-0 z-[70] border-t-2 border-bad bg-hot text-white shadow-[0_-4px_16px_rgba(0,0,0,0.25)]">
        <div class="mx-auto flex max-w-[1180px] flex-wrap items-center gap-x-4 gap-y-2 px-card py-3">
            <div class="flex min-w-0 flex-1 items-center gap-2">
                <x-heroicon-s-lifebuoy class="size-icon-lg shrink-0" />
                <div class="min-w-0 text-sm">
                    <span class="font-bold uppercase tracking-[0.06em]">Modo de suporte</span>
                    <span>·</span>
                    <span class="truncate font-semibold">{{ SupportSession::organizationName() }}</span>
                </div>
            </div>

            <div class="flex items-center gap-2 text-xs">
                @if (SupportSession::allowsWrites())
                    <span class="rounded-full bg-white px-2.5 py-1 font-bold text-hot">Edição liberada</span>
                @else
                    <span class="rounded-full border border-white px-2.5 py-1 font-semibold">Somente leitura</span>
                @endif

                {{-- An absolute time and not "expira em 12 minutos": the page
                     stays open while somebody reads, and a countdown rendered
                     once is wrong a minute later. --}}
                <span class="font-medium">até {{ SupportSession::expiresAt()?->format('H:i') }}</span>
            </div>

            <div class="flex items-center gap-2">
                @unless (SupportSession::allowsWrites())
                    <form method="POST" action="{{ route('superadmin.support.writes') }}">
                        @csrf
                        <x-forms.button
                            variant="ghost"
                            class="h-8 border-2 border-white bg-hot px-3 text-xs font-semibold text-white hover:bg-white hover:text-hot"
                        >
                            Liberar edição
                        </x-forms.button>
                    </form>
                @endunless

                <form method="POST" action="{{ route('superadmin.support.destroy') }}">
                    @csrf
                    @method('DELETE')
                    <x-forms.button
                        variant="ghost"
                        class="h-8 border-2 border-white bg-white px-3 text-xs font-bold text-hot"
                    >
                        Sair do suporte
                    </x-forms.button>
                </form>
            </div>
        </div>
    </div>

    {{-- The bar covers the last rows of any page that scrolls to its end. --}}
    <div class="h-14" aria-hidden="true"></div>
@endif
