@php
    $total = $questions->count();
@endphp

{{--
    "Para decidir hoje" — one question at a time, the rest as pages under it.

    Every card is in the markup and `follow-up-queue.js` only picks which one is
    showing (`data-state`) and how each page of the pile is drawn (`data-look`):
    the next one named, two more as edges, all of them laid out as a list while
    the pile is hovered, focused from the keyboard, or tapped once on a phone.
    The looks below are the server's first drawing, so the page is right before
    the script runs.
--}}
<div id="{{ $slotId }}" class="scroll-mt-1" data-ak-follow-up-queue>
    <div class="flex flex-wrap items-end justify-between gap-x-4 gap-y-2.5">
        <x-section-title>Para decidir hoje</x-section-title>

        @if ($total > 1)
            {{-- The arrows have no frame: beside a title, two boxed buttons
                 outweighed the title. The count is plain text in the body
                 face — mono is for a time or a counter standing alone. --}}
            <div class="flex items-center gap-0.5">
                <span class="mr-1.5 text-xs tabular-nums text-muted"><span data-queue-position>{{ $current + 1 }}</span> de {{ $total }}</span>
                <x-forms.button type="button" variant="icon" class="h-8! w-8! border-0! bg-transparent!" aria-label="Decisão anterior" data-queue-step="-1">
                    <x-heroicon-o-chevron-left />
                </x-forms.button>
                <x-forms.button type="button" variant="icon" class="h-8! w-8! border-0! bg-transparent!" aria-label="Próxima decisão" data-queue-step="1">
                    <x-heroicon-o-chevron-right />
                </x-forms.button>
            </div>
        @endif
    </div>

    {{-- The answer just given, and the way to take it back. A one-tap answer is
         only safe when it can be undone, which is what lets "Não fechou —
         encerrar" go without a confirmation dialog. --}}
    @if ($undo)
        <form id="follow-up-undo-form" class="contents">
            @csrf
            @method('DELETE')
        </form>
        <div role="status" class="mt-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-field border border-good-line bg-good-soft px-4 py-2.5 text-sm text-good-ink">
            <span>
                <span class="font-semibold">{{ \Illuminate\Support\Str::before(\Illuminate\Support\Str::squish($undo->customer->name), ' ') }}:</span>
                {{ $undo->action->done($undo->signal) }}
            </span>
            <x-forms.button variant="link" class="text-good-ink! hover:text-ink!"
                            data-ak-ajax="follow-up-undo-form"
                            data-ak-action="{{ route('follow-up.destroy', $undo) }}">Desfazer</x-forms.button>
        </div>
    @endif

    @if ($total === 0)
        <p class="mt-3 text-sm text-muted">
            Nada esperando por você agora. Volto a perguntar quando algo esfriar: uma promessa que vencer, uma tarefa que
            ficar para trás ou uma negociação que passar do prazo da etapa.
        </p>
    @else
        <div class="mt-3.5">
            @foreach ($questions as $index => $question)
                @php
                    $customer = $question->customer;
                    $formId = "follow-up-{$customer->id}-form";
                    $sendId = "follow-up-{$customer->id}-send";
                @endphp

                <article id="follow-up-{{ $customer->id }}"
                         data-queue-card
                         data-index="{{ $index }}"
                         data-state="{{ $index === $current ? 'current' : 'hidden' }}"
                         @class([
                             'relative z-[4] flex flex-wrap overflow-hidden rounded-lane border border-line-2 bg-surface shadow-[0_8px_24px_rgba(16,24,40,.05)]',
                             'transition duration-200 motion-reduce:transition-none',
                             'data-[state=hidden]:hidden data-[state=leaving]:-translate-y-2.5 data-[state=leaving]:opacity-0 data-[state=entering]:translate-y-4 data-[state=entering]:opacity-0',
                             'motion-safe:animate-step-settle' => $settle && $index === $current,
                         ])>

                    {{-- Left · what this is about, and the evidence. A neutral
                         fill: the amber it used to wear painted every question
                         as an alarm, "ainda negociando" included. The tone is the
                         eyebrow's, which names what went cold. --}}
                    <aside class="flex min-w-0 max-w-full flex-[1_1_20rem] flex-col gap-5 bg-raised p-6 sm:p-8">
                        <div class="flex flex-col gap-1.5">
                            <div class="text-xs font-bold uppercase tracking-[0.04em] text-hot-ink">{{ $question->eyebrow }}</div>
                            <h3 class="font-display text-xl font-semibold leading-tight tracking-[-0.01em] text-ink">
                                <x-customers.link :customer="$customer" class="text-ink no-underline hover:underline hover:underline-offset-2">{{ $question->title }}</x-customers.link>
                            </h3>
                            <p class="text-sm text-muted">{{ $question->lead }}</p>
                        </div>

                        @if ($question->quote)
                            <figure class="flex flex-col gap-1.5">
                                <figcaption class="text-xs font-semibold text-muted">O que o cliente disse</figcaption>
                                <blockquote class="max-w-80 self-start rounded-[12px_12px_12px_3px] bg-surface px-3.5 py-2.5 text-sm text-ink shadow-xs">
                                    “{{ \Illuminate\Support\Str::limit($question->quote->content, 220) }}”
                                </blockquote>
                                <div class="text-xs text-muted">
                                    {{ $question->firstName() }} · {{ $question->quote->occurred_at->format('d/m, H:i') }}
                                </div>
                            </figure>
                        @endif

                        @if ($question->highlights !== [])
                            <div class="flex flex-col gap-2.5">
                                @foreach ($question->highlights as $highlight)
                                    <div>
                                        <div @class(['text-xs font-bold uppercase tracking-[0.04em]', $highlight->kind->labelClasses()])>{{ $highlight->kind->label() }}@if ($highlight->due_on) <span class="font-mono font-normal normal-case tracking-normal text-meta">· {{ $highlight->dueOn() }}</span>@endif</div>
                                        <p class="mt-0.5 text-sm text-ink">{{ $highlight->text }}</p>
                                    </div>
                                @endforeach
                            </div>
                        @endif

                        <ul class="flex flex-col gap-2">
                            @foreach ($question->lines as $line)
                                <li class="flex items-start gap-2 text-sm text-body">
                                    <span aria-hidden="true" class="mt-[7px] size-1.5 shrink-0 rounded-full bg-faint"></span>
                                    {{ $line }}
                                </li>
                            @endforeach
                        </ul>
                    </aside>

                    {{-- Right · the one thing to decide --}}
                    <section class="flex min-w-0 flex-[999_1_30rem] flex-col gap-6 p-6 sm:p-9">
                        <div class="flex flex-col gap-2">
                            <div class="flex items-center gap-1.5 text-xs font-bold uppercase tracking-[0.04em] text-accent">
                                <x-heroicon-o-sparkles class="size-icon" />
                                O AKOP Pro pergunta
                            </div>
                            <h2 class="font-display text-2xl font-semibold leading-tight tracking-[-0.02em] text-ink">{{ $question->ask }}</h2>
                            <p class="text-body">{{ $question->why }}</p>
                        </div>

                        @if ($question->opening())
                            {{-- A quotation, not a card inside the card. --}}
                            <div class="border-l-[3px] border-accent-line py-0.5 pl-4">
                                <div class="flex items-center justify-between gap-3 text-xs text-muted">
                                    <span class="font-semibold">Mensagem sugerida · você envia do seu WhatsApp</span>
                                    <x-forms.button type="button" variant="link"
                                                    class="text-xs! font-normal! text-muted! hover:text-ink!"
                                                    data-ak-copy-text="{{ $question->opening() }}">Copiar</x-forms.button>
                                </div>
                                <p class="mt-1.5 text-sm leading-relaxed text-ink">{{ $question->opening() }}</p>
                            </div>
                        @elseif ($question->canSuggestMessage())
                            {{-- The consent for a model call, as on the customer
                                 screen: the home never spends one by being opened. --}}
                            <form id="follow-up-{{ $customer->id }}-message-form" class="contents">
                                @csrf
                            </form>
                            {{-- The sentence has a basis, not `flex-1`: from a zero
                                 basis it never forces the wrap, and on a phone the
                                 nowrap button squeezed it into a column of words. --}}
                            <div class="flex flex-wrap items-center gap-3 rounded-field border border-accent-line bg-accent-soft px-4 py-3">
                                <p class="min-w-0 flex-[1_1_15rem] text-sm text-body">Quer que eu escreva a mensagem? Leio a conversa e sugiro como abrir — às vezes a resposta é esperar.</p>
                                <x-forms.button variant="ghost" class="shrink-0 text-xs"
                                                data-ak-ajax="follow-up-{{ $customer->id }}-message-form"
                                                data-ak-action="{{ route('follow-up.message', $customer) }}">Escrever a mensagem</x-forms.button>
                            </div>
                        @elseif ($question->opensWhatsapp() && $question->advice)
                            <p class="text-sm text-muted">Não achei base para sugerir uma mensagem — abra a conversa e escreva do seu jeito.</p>
                        @endif

                        <form id="{{ $formId }}" class="contents">
                            @csrf
                            <input type="hidden" name="signal" value="{{ $question->signal()->value }}">
                            <input type="hidden" name="subject_id" value="{{ $question->subjectId() }}">
                            <input type="hidden" name="next" value="{{ $nextAfter($index) }}">
                        </form>

                        <div class="flex flex-wrap items-center gap-2">
                            @foreach ($question->choices as $position => $choice)
                                @php
                                    $action = route('follow-up.store', [$customer, $choice['action']]);
                                    $variant = match ($position) { 0 => 'primary', 1 => 'ghost', default => 'link' };
                                @endphp

                                @if ($position === 0 && $question->opensWhatsapp())
                                    @if ($question->whatsappUrl())
                                        {{-- The chat opens in the seller's own app, which
                                             sends it: native, so free, where a Cloud API
                                             send would be billed. The answer is recorded
                                             by the hidden button the script presses as
                                             the link opens. --}}
                                        <x-forms.button :href="$question->whatsappUrl()" target="_blank" rel="noopener noreferrer"
                                                        data-ak-follow-up-send="{{ $sendId }}">
                                            <x-heroicon-o-paper-airplane />
                                            {{ $choice['label'] }}
                                        </x-forms.button>
                                        <x-forms.button id="{{ $sendId }}" class="hidden!" aria-hidden="true" tabindex="-1"
                                                        data-ak-ajax="{{ $formId }}" data-ak-action="{{ $action }}">{{ $choice['label'] }}</x-forms.button>
                                    @else
                                        <x-customers.link :customer="$customer" variant="ghost">Sem WhatsApp — ver o cliente</x-customers.link>
                                    @endif
                                @else
                                    <x-forms.button :variant="$variant"
                                                    data-ak-ajax="{{ $formId }}" data-ak-action="{{ $action }}">{{ $choice['label'] }}</x-forms.button>
                                @endif
                            @endforeach
                        </div>

                        <p class="mt-auto pt-3.5 text-xs text-muted">
                            Cada resposta fica registrada e deixa este cliente fora da fila por um tempo. Se clicar errado, dá para desfazer logo em seguida.
                        </p>
                    </section>
                </article>
            @endforeach

            {{-- The pile under the card --}}
            @if ($total > 1)
                <div data-queue-pile data-open="false" class="group/pile relative z-[3] flex flex-col pb-1" aria-label="Próximas decisões">
                    @foreach ($pile() as $row)
                        <a href="#follow-up-{{ $row['question']->customer->id }}"
                           data-queue-pick="{{ $row['index'] }}"
                           data-look="{{ $row['look'] }}"
                           data-first="{{ $row['first'] ? 'true' : 'false' }}"
                           class="group/row relative mx-auto box-border flex w-[calc(100%-2rem)] items-center gap-2.5 overflow-hidden border border-line-2 px-5 text-left no-underline transition-all duration-200 motion-reduce:transition-none
                                  data-[look=self]:hidden data-[look=tucked]:hidden
                                  data-[look=front]:z-[3] data-[look=front]:-mt-[13px] data-[look=front]:h-14 data-[look=front]:rounded-b-lane data-[look=front]:border-t-transparent data-[look=front]:bg-surface data-[look=front]:pt-[13px] data-[look=front]:shadow-[0_6px_16px_rgba(16,24,40,.04)]
                                  data-[look=edge1]:z-[2] data-[look=edge1]:-mt-1.5 data-[look=edge1]:h-[15px] data-[look=edge1]:w-[calc(100%-4rem)] data-[look=edge1]:rounded-b-lane data-[look=edge1]:border-t-transparent data-[look=edge1]:bg-raised/60
                                  data-[look=edge2]:z-[1] data-[look=edge2]:-mt-1.5 data-[look=edge2]:h-[13px] data-[look=edge2]:w-[calc(100%-6rem)] data-[look=edge2]:rounded-b-lane data-[look=edge2]:border-line data-[look=edge2]:border-t-transparent data-[look=edge2]:bg-raised
                                  data-[look=open]:mt-2 data-[look=open]:h-[52px] data-[look=open]:rounded-lane data-[look=open]:bg-surface data-[look=open]:first:mt-2.5 data-[look=open]:hover:border-accent-line data-[look=open]:hover:bg-accent-soft data-[look=open]:focus-visible:border-accent-line data-[look=open]:focus-visible:bg-accent-soft">
                            <span class="w-16 shrink-0 text-xs font-bold uppercase tracking-[0.04em] text-meta transition-opacity group-data-[look=edge1]/row:opacity-0 group-data-[look=edge2]/row:opacity-0">
                                <span class="group-data-[first=false]/row:hidden">A seguir</span>
                                <span class="group-data-[first=true]/row:hidden">Depois</span>
                            </span>
                            <span class="min-w-0 flex-1 truncate text-sm text-body transition-opacity group-data-[look=edge1]/row:opacity-0 group-data-[look=edge2]/row:opacity-0">
                                <span class="font-semibold text-ink">{{ $row['question']->firstName() }}</span> · {{ $row['question']->eyebrow }}
                            </span>
                            <span class="hidden shrink-0 text-xs text-muted group-data-[look=front]/row:inline">{{ $total > 2 ? 'e mais '.($total - 2) : 'é a última' }}</span>
                            <span class="hidden shrink-0 items-center gap-1 text-sm font-semibold text-accent group-data-[look=open]/row:inline-flex">
                                Abrir <x-heroicon-o-chevron-right class="size-icon-xs" />
                            </span>
                        </a>
                    @endforeach

                    {{-- A phone has no hover, so the first tap lays the pile out
                         and this is the way back. --}}
                    <x-forms.button type="button" variant="link"
                                    class="mx-auto mt-2.5 hidden! text-muted! group-data-[open=tap]/pile:inline-flex!"
                                    data-queue-pile-close>Fechar lista</x-forms.button>
                </div>
            @endif
        </div>

    @endif

    {{-- Outside the empty branch: with every customer looked at on "esperar",
         the pile is empty and there are still others behind them. --}}
    @if ($more > 0)
        <p class="mt-3 text-xs text-muted">
            @if ($total === 0)
                Há mais {{ $more }} para olhar — aparecem quando estas leituras vencerem.
            @else
                Mais {{ $more }} depois destas — aparecem conforme você responde.
            @endif
        </p>
    @endif

    {{-- "Esperar" is a correct answer, not a warning, so it is never coloured. --}}
    @if ($notNow->isNotEmpty())
        <p class="mt-4 text-xs text-muted">
            <span class="font-semibold text-body">Também olhei, e não é hora:</span>
            @foreach ($notNow as $item)
                <x-customers.link :customer="$item['customer']" class="text-body no-underline hover:underline">{{ $item['customer']->name }}</x-customers.link>{{ $item['until'] ? ' — '.$item['until'] : '' }}{{ $loop->last ? '.' : ';' }}
            @endforeach
        </p>
    @endif
</div>
