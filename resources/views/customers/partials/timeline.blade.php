<div id="{{ $slotId }}">
    @if ($personalOffered)
        {{-- The direct connection writes every chat that starts on a seller's WhatsApp, so
             a personal one can land here. Two clicks, because what it does is
             permanent: the messages are deleted and the number never enters
             again from this seller's phone. --}}
        <div class="mb-4 text-sm text-muted">
            Esta conversa entrou pelo seu WhatsApp.
            <x-forms.button type="button" variant="link" data-ak-toggle="customer-{{ $customer->id }}-personal"
                data-ak-toggle-classes="hidden">
                É pessoal?
            </x-forms.button>

            <form id="customer-{{ $customer->id }}-personal" class="mt-2 hidden rounded-field border border-hot-line bg-hot-soft px-3 py-2.5 text-hot-ink">
                @csrf
                <p>
                    As mensagens que o AKOP Pro trouxe do seu WhatsApp para esta conversa são apagadas de vez, e nada mais
                    deste número entra pelo seu celular. Se não sobrar mais nada, a conversa sai da lista.
                </p>
                <x-forms.button variant="danger" class="mt-2" data-ak-ajax="customer-{{ $customer->id }}-personal"
                    data-ak-action="{{ route('customers.personal.store', $customer) }}">
                    Sim, é pessoal
                </x-forms.button>
            </form>
        </div>
    @endif

    {{-- The only way, from the screen, to put a call or a meeting into the
         history. Everything else in this list arrived through the webhook.
         Folded behind a link, like "Novo negócio": a text box always on
         screen reads as a form waiting to be filled. The slot comes back
         with it folded again after a save. --}}
    <div class="mb-4">
        <x-forms.button type="button" variant="link" class="text-sm! no-underline!"
            data-ak-toggle="customer-{{ $customer->id }}-interaction-form" data-ak-toggle-classes="hidden flex">
            <x-heroicon-o-plus class="size-icon-xs!" />
            Nova atividade
        </x-forms.button>
    </div>

    <form id="customer-{{ $customer->id }}-interaction-form" class="mb-5 hidden flex-col gap-2">
        @csrf

        <x-forms.textarea
            name="content"
            rows="2"
            placeholder="Ligou, reuniu, combinou algo? Escreva aqui…"
        />

        <div class="flex items-center justify-end gap-2">
            <div class="w-44">
                <x-forms.select name="type">
                    @foreach ($loggableTypes as $loggable)
                        <option value="{{ $loggable->value }}" @selected($loop->first)>{{ $loggable->label() }}</option>
                    @endforeach
                </x-forms.select>
            </div>

            <x-forms.button
                class="shrink-0"
                data-ak-ajax="customer-{{ $customer->id }}-interaction-form"
                data-ak-action="{{ route('customers.interactions.store', $customer) }}"
            >
                Registrar
            </x-forms.button>
        </div>
    </form>

    {{-- Narrows the history by words and by a period. Applied on Enter and on
         change, like every filter here (execute-filters.js), and re-rendered
         with the list, so what the fields say is always what the list shows.
         `filter[shown]` is how far "Ver mais" has opened, and a new search or
         period starts again from the first page (`reset`). --}}
    @php
        $applies = fn (string $event) => json_encode([
            'formId' => $filterFormId,
            'url' => $filterUrl,
            'event' => $event,
            'reset' => ['filter[shown]', 'filter[around]', 'filter[after]', 'filter[before]'],
        ]);
        $periodSet = filled($filters['from']) || filled($filters['to']);
        $periodId = $filterFormId.'-period';
    @endphp

    <form id="{{ $filterFormId }}" class="mb-5 flex flex-col gap-2">
        <input type="hidden" name="filter[shown]" value="{{ $filters['shown'] > $page ? $filters['shown'] : '' }}">
        {{-- The window around a message named by "ver no histórico": which one, and
             how far each end was opened. Here so the next request carries them. --}}
        <input type="hidden" name="filter[around]" value="{{ $filters['around'] ?: '' }}">
        <input type="hidden" name="filter[after]" value="{{ $inContext && $filters['after'] > $contextAfter ? $filters['after'] : '' }}">
        <input type="hidden" name="filter[before]" value="{{ $inContext && $filters['before'] > $contextBefore ? $filters['before'] : '' }}">

        <div class="flex items-center gap-3">
            <x-forms.input
                name="filter[search]"
                icon="magnifying-glass"
                placeholder="Buscar nas mensagens… (Enter)"
                aria-label="Buscar nas mensagens"
                value="{{ $filters['search'] }}"
                class="grow"
                data-ak-filters="{{ $applies('keypress') }}"
            />
            {{-- The two dates stay folded until a period is wanted — or is
                 already set, in which case they say so by being open. --}}
            <x-forms.button type="button" variant="link" class="shrink-0 text-xs! font-normal! text-muted! hover:text-ink!"
                data-ak-toggle="{{ $periodId }}" data-ak-toggle-classes="hidden grid">
                Período
            </x-forms.button>
        </div>

        <div id="{{ $periodId }}" @class(['grid-cols-1 gap-2 sm:grid-cols-2', 'hidden' => ! $periodSet, 'grid' => $periodSet])>
            <label class="flex flex-col gap-1 text-xs text-muted">
                De
                <x-forms.input type="datetime-local" name="filter[from]" value="{{ $filters['from'] }}"
                    data-ak-filters="{{ $applies('change') }}" />
            </label>
            <label class="flex flex-col gap-1 text-xs text-muted">
                Até
                <x-forms.input type="datetime-local" name="filter[to]" value="{{ $filters['to'] }}"
                    data-ak-filters="{{ $applies('change') }}" />
            </label>
        </div>

        @if ($filtering)
            <div>
                <x-forms.button type="button" variant="link" class="text-xs!"
                    data-ak-filters="{{ json_encode([
                        'formId' => $filterFormId,
                        'url' => $filterUrl,
                        'setFilters' => ['filter[search]' => '', 'filter[from]' => '', 'filter[to]' => '', 'filter[shown]' => '', 'filter[around]' => '', 'filter[after]' => '', 'filter[before]' => ''],
                    ]) }}">
                    Limpar busca
                </x-forms.button>
            </div>
        @endif
    </form>

    @if ($interactions->isEmpty() && $filtering)
        <div class="rounded-field border border-dashed border-line-2 bg-raised p-8 text-center text-sm text-muted">
            Nada encontrado com essa busca.
        </div>
    @elseif ($interactions->isEmpty())
        <div class="rounded-field border border-dashed border-line-2 bg-raised p-8 text-center text-sm text-muted">
            Nenhuma interação registrada {{ $customer->isColleagueThread() ? 'nesta conversa' : 'com este cliente' }} ainda.
        </div>
    @else
        @if ($inContext)
            {{-- A window, not the history: say so, and how to get back. --}}
            <div class="mb-4 flex flex-wrap items-center gap-x-2 text-sm text-muted">
                <span>Mostrando a conversa em torno de {{ $focusedAt?->format('d/m/Y H:i') }}.</span>
                <x-forms.button type="button" variant="link" class="text-sm!"
                    data-ak-filters="{{ json_encode([
                        'formId' => $filterFormId,
                        'url' => $filterUrl,
                        'setFilters' => ['filter[around]' => '', 'filter[after]' => '', 'filter[before]' => ''],
                    ]) }}">
                    Voltar ao histórico recente
                </x-forms.button>
            </div>

            @if ($hasNewer)
                <div class="mb-5 flex justify-center">
                    <x-forms.button type="button" variant="ghost"
                        data-ak-filters="{{ json_encode([
                            'formId' => $filterFormId,
                            'url' => $filterUrl,
                            'setFilters' => ['filter[after]' => $filters['after'] + $page],
                        ]) }}">
                        Ver mensagens mais recentes
                    </x-forms.button>
                </div>
            @endif
        @endif

        {{-- Grouped by day, the way a chat is read: the day once, then each
             message with its time. No rail of circles and lines — this is a
             page of prose, and the type's icon on the first line says what
             the row is. --}}
        <div class="flex flex-col gap-4">
            @php $lastDay = null; @endphp
            @foreach ($interactions as $interaction)
                @php
                    $type = $interaction->type;
                    $status = $interaction->deliveryStatus();
                    $outbound = $interaction->outbound();
                    // A file says as much as the words beside it, so it follows them.
                    $attachment = $interaction->textVisibleTo($viewer) ? $interaction->attachment() : null;

                    $at = $interaction->occurred_at;
                    $day = $at?->toDateString();
                    $dayLabel = match (true) {
                        $at === null => 'Sem data',
                        $at->isToday() => 'Hoje',
                        $at->isYesterday() => 'Ontem',
                        $at->isCurrentYear() => \Illuminate\Support\Str::ucfirst($at->translatedFormat('l, j \\d\\e F')),
                        default => \Illuminate\Support\Str::ucfirst($at->translatedFormat('l, j \\d\\e F \\d\\e Y')),
                    };
                @endphp

                @if ($day !== $lastDay)
                    @php $lastDay = $day; @endphp
                    <div @class(['text-xs font-bold uppercase tracking-[0.04em] text-faint', 'mt-2' => ! $loop->first])>{{ $dayLabel }}</div>
                @endif

                {{-- `data-focus` marks the message a "ver no histórico" link named — an
                     attribute and not a class, so `history-link.js` can move it. --}}
                <div id="interaction-{{ $interaction->id }}" data-focus="{{ $interaction->id === $focusId ? 'true' : 'false' }}"
                    class="flex scroll-mt-9 gap-2.5 rounded-field data-[focus=true]:bg-accent-soft data-[focus=true]:px-2 data-[focus=true]:py-1.5">
                    <span class="flex h-[1lh] w-4 shrink-0 items-center justify-center text-faint" title="{{ $type->label() }}">
                        <x-dynamic-component :component="'heroicon-o-'.$type->icon()" class="size-icon-xs" />
                    </span>

                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-baseline gap-x-2">
                            <span class="text-xs font-semibold text-ink">{{ $type->label() }}</span>

                            @if ($outbound)
                                <span class="text-xs text-muted">enviada</span>
                            @elseif ($interaction->metadata['direction'] ?? null)
                                <span class="text-xs text-muted">recebida</span>
                            @endif

                            @if ($at)
                                <span class="font-mono text-xs text-faint" title="{{ $at->format('d/m/Y H:i') }}">{{ $at->format('H:i') }}</span>
                            @endif
                        </div>

                        @if ($interaction->textVisibleTo($viewer))
                            <p class="mt-1 whitespace-pre-line text-sm leading-relaxed text-body">{{ $interaction->content }}</p>
                        @else
                            <x-customers.private-text class="mt-1" />
                        @endif

                        @if ($interaction->isAudio())
                            {{-- The words above were spoken, and read by a machine. Saying so is
                                 not decoration: it is what stops a transcription error from being
                                 read as something the customer actually wrote. --}}
                            <div class="mt-1.5 flex items-center gap-1.5 text-xs text-meta">
                                <x-heroicon-o-microphone class="size-icon-xs" />

                                @if ($interaction->awaitingTranscription())
                                    <span>Transcrevendo o áudio…</span>
                                @elseif ($interaction->transcriptionStatus() === 'done')
                                    <span>Transcrição automática</span>
                                @else
                                    <span>Áudio sem transcrição</span>
                                @endif
                            </div>
                        @endif

                        @if ($attachment)
                            {{-- Kept so it can be found again, not read: nothing here
                                 transcribes or describes the file. --}}
                            @if ($interaction->attachmentIsImage())
                                <a href="{{ $attachment->showUrl() }}"
                                   target="_blank" rel="noopener"
                                   class="mt-2 block w-fit overflow-hidden rounded-field border border-line">
                                    <img src="{{ $attachment->showUrl() }}"
                                         alt="{{ $attachment->name }}"
                                         loading="lazy"
                                         class="max-h-64 max-w-full object-cover">
                                </a>
                            @else
                                <a href="{{ $attachment->showUrl() }}"
                                   class="mt-2 flex w-fit max-w-full items-center gap-2 rounded-field border border-line bg-raised px-3 py-2 text-sm text-body hover:border-line-2">
                                    <x-heroicon-o-paper-clip class="size-icon shrink-0 text-muted" />
                                    <span class="truncate">{{ $attachment->name }}</span>
                                    <span class="shrink-0 font-mono text-xs text-meta">
                                        {{ number_format($attachment->size / 1024, 0, ',', '.') }} KB
                                    </span>
                                </a>
                            @endif
                        @elseif (in_array($interaction->attachmentStatus(), ['pending', 'processing'], true))
                            <div class="mt-1.5 flex items-center gap-1.5 text-xs text-meta">
                                <x-heroicon-o-paper-clip class="size-icon-xs" />
                                <span>Guardando o anexo…</span>
                            </div>
                        @endif

                        @if ($status)
                            {{-- The receipt only exists for outgoing messages: without it, a
                                 message refused by Meta looks just like a delivered one. --}}
                            <div class="mt-1.5 flex flex-wrap items-center gap-1.5 {{ $status->toneClasses() }}">
                                <x-dynamic-component :component="'heroicon-o-'.$status->icon()" class="size-icon-xs" />
                                <span class="text-xs font-medium">{{ $status->label() }}</span>

                                @if ($interaction->deliveryStatusAt())
                                    <span class="font-mono text-xs text-meta">{{ $interaction->deliveryStatusAt()->format('d/m H:i') }}</span>
                                @endif

                                @if ($interaction->deliveryError())
                                    <span class="text-xs text-bad">· {{ $interaction->deliveryError() }}</span>
                                @endif
                            </div>
                        @endif

                        {{-- `user_id` says whose conversation this is, not who wrote the
                             message: RecordWhatsAppEvent stamps the salesperson who owns
                             the number on both directions. Signing an inbound message with
                             it put the salesperson's name under words the customer said —
                             loudest on a transcribed audio, where the customer speaks in
                             the first person. An interaction with no direction at all (a
                             note, a meeting) is the case where the user really is the
                             author. --}}
                        @if ($interaction->inbound())
                            <div class="mt-1 text-xs text-faint">{{ $customer->name }}</div>
                        @elseif ($interaction->user)
                            <div class="mt-1 text-xs text-faint">{{ $interaction->user->name }}</div>
                        @endif
                    </div>

                    {{-- Only what a person put here. A message the webhook recorded is a
                         record of what was actually said, and removing one would leave
                         the history disagreeing with the conversation it came from.
                         `InteractionController::destroy()` enforces the same rule — a
                         button is not a permission. --}}
                    @if ($interaction->loggedByHand())
                        <form id="interaction-{{ $interaction->id }}-delete-form" class="contents">
                            @csrf
                            @method('DELETE')
                        </form>

                        <x-forms.button
                            type="button"
                            variant="icon"
                            class="h-8! w-8! shrink-0 border-0! bg-transparent! text-faint hover:text-bad!"
                            data-ak-ajax="interaction-{{ $interaction->id }}-delete-form"
                            data-ak-action="{{ route('customers.interactions.destroy', [$customer, $interaction]) }}"
                            aria-label="Apagar registro"
                            title="Apagar registro"
                        >
                            <x-heroicon-o-trash class="size-icon-xs!" />
                        </x-forms.button>
                    @endif
                </div>
            @endforeach
        </div>

        {{-- Re-renders the slot with one page more, rather than appending: the
             list stays one answer to one request, and every other caller of
             the slot (logging, "É pessoal") redraws it the same way. --}}
        @if ($hasMore)
            <div class="mt-5 flex justify-center">
                <x-forms.button type="button" variant="ghost"
                    data-ak-filters="{{ json_encode([
                        'formId' => $filterFormId,
                        'url' => $filterUrl,
                        'setFilters' => $inContext
                            ? ['filter[before]' => $filters['before'] + $page]
                            : ['filter[shown]' => $filters['shown'] + $page],
                    ]) }}">
                    {{ $inContext ? 'Ver mensagens anteriores' : 'Ver mais' }}
                </x-forms.button>
            </div>
        @endif
    @endif
</div>
