{{--
    "Destaques" — what stood out in the conversations, each with its label, the
    day it was said and the message it came from.

    The label carries the colour and nothing else does ("no boxes is not no
    colour"). The line is the model's and shows to anybody who sees the
    customer, as a task's description does; the exact words show only to
    whoever may read the message, and only while it still says them
    (`ConversationHighlight::quoteVisibleTo()`).
--}}
<div id="{{ $slotId }}" class="scroll-mt-1">
    <x-section-title>Destaques</x-section-title>
    <div class="mt-0.5 text-xs text-faint">O que se destacou nas conversas — lido pelo AKOP Pro, sempre com a mensagem de onde veio</div>

    @if ($highlights->isEmpty())
        <p class="mt-3 text-sm text-muted">
            Nada se destacou nas conversas recentes. Quando o cliente disser o que quer, levantar uma objeção, disser
            quem decide ou até quanto pode aprovar, der um sinal de compra ou falar de um prazo, aparece aqui.
        </p>
    @else
        <div class="mt-2 flex flex-col">
            @foreach ($highlights as $highlight)
                <form id="highlight-{{ $highlight->id }}-form" class="contents">
                    @csrf
                    @method('DELETE')
                </form>

                <div class="border-t border-line py-3 first:border-t-0">
                    {{-- The day sits with the label — when it was said is part
                         of what kind of thing it is; the links stay on their
                         own quiet line. --}}
                    <div @class(['text-xs font-bold uppercase tracking-[0.04em]', $highlight->kind->labelClasses()])>
                        {{ $highlight->kind->label() }}
                        <span class="font-normal normal-case tracking-normal text-faint">· {{ $highlight->saidOn() }}</span>
                        @if ($highlight->due_on)
                            <span class="font-normal normal-case tracking-normal text-meta">· {{ $highlight->dueOn() }}</span>
                        @endif
                    </div>
                    <p class="mt-1 text-sm text-ink">{{ $highlight->text }}</p>

                    @if ($highlight->quoteVisibleTo(auth()->user()))
                        <p class="mt-1 text-sm text-muted">“{{ \Illuminate\Support\Str::limit($highlight->quote, 220) }}”</p>
                    @endif

                    <div class="mt-1 flex flex-wrap items-center gap-x-1.5 text-xs text-faint">
                        <a href="{{ \App\View\Components\Customers\Timeline::historyUrl($customer, $highlight->interaction_id) }}" data-ak-history-link="interaction-{{ $highlight->interaction_id }}" class="text-faint underline underline-offset-2 hover:text-ink">ver no histórico</a>
                        <span aria-hidden="true">·</span>
                        <x-forms.button variant="link" class="text-xs! font-normal! text-faint! hover:text-ink!"
                                        data-ak-ajax="highlight-{{ $highlight->id }}-form"
                                        data-ak-action="{{ route('customers.highlights.destroy', [$customer, $highlight]) }}">Não é isso</x-forms.button>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</div>
