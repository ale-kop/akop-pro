<x-layouts.layout title="Visão geral">
    {{-- The organization's mark lives in the bar above the page (the row that
         is otherwise empty on this screen), not in the body. --}}
    <x-slot:leading>
        <x-profile.org-brand :organization="$organization" :can-edit="$user->can('update', $organization)" />
    </x-slot:leading>

    {{-- The date reads as the second half of the greeting, on its line. --}}
    <div class="mt-6 flex flex-wrap items-baseline gap-x-3.5 gap-y-1">
        <div class="font-display text-2xl font-semibold leading-[1.15] tracking-[-0.02em] text-ink">
            Bom dia, {{ $firstName }}
        </div>
        <p class="text-sm text-muted">{{ \Illuminate\Support\Str::ucfirst(now()->translatedFormat('l, j \\d\\e F')) }}</p>
    </div>

    {{-- Where the WhatsApp setup stands, and the door to it: the steps open in
         #focus-modal, away from the rest of the page. Once both are done it is
         one line of status, and a dropped connection reopens it. --}}
    <x-profile.whatsapp-setup-entry :user="$user" :auto-open="$openWhatsappSetup" />

    {{-- The questions come first: what went cold, and the one thing to decide
         about it. See `App\Services\FollowUpQueue`. --}}
    <div class="mt-8">
        <x-profile.follow-ups :user="$user" />
    </div>

    {{-- body — flows like a document: a heading and spacing mark each section,
         no card wrapper. The kanban board is the one exception — its columns
         are a grid of distinct peer buckets by design, not a container around
         prose. --}}
    <x-profile.home-agenda :user="$user" :weekly-agenda="$weeklyAgenda" :owed-to-me="$owedToMe" />

    {{-- What stood out in the conversations lately. The label carries the
         colour; the line is the model's, so it shows without the quote — the
         exact words stay on the customer page, for whoever may read them. --}}
    @if ($highlights->isNotEmpty())
        <section class="mt-12">
            <x-section-title>Destaques das conversas</x-section-title>
            <div class="mt-4 grid grid-cols-[repeat(auto-fit,minmax(15rem,1fr))] gap-x-7 gap-y-5">
                @foreach ($highlights as $highlight)
                    <div class="min-w-0">
                        <div @class(['text-xs font-bold uppercase tracking-[0.04em]', $highlight->kind->labelClasses()])>{{ $highlight->kind->label() }}</div>
                        <p class="mt-1 text-sm text-ink">{{ $highlight->text }}</p>
                        <div class="mt-0.5 text-xs text-muted">
                            <a href="{{ \App\View\Components\Customers\Timeline::historyUrl($highlight->customer, $highlight->interaction_id) }}" class="text-muted no-underline hover:text-ink hover:underline">{{ $highlight->customer->name }}</a>
                            · {{ $highlight->saidOn() }}
                        </div>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    <div class="mt-12">
        <x-section-title>Meus clientes</x-section-title>

        {{-- The same lane the agenda's board draws (x-agenda.lane): a pastel
             head over a lighter body of the same hue. One idiom for a column
             of peer cards, wherever it is. --}}
        <div class="mt-4 flex gap-2.5 overflow-x-auto pb-2">
            @foreach ($stageBuckets as $bucket)
                <div class="flex min-h-24 w-96 shrink-0 flex-col overflow-hidden rounded-lane bg-lane-slate-body">
                    <div class="flex items-center gap-2 bg-lane-slate px-3 py-2 text-lane-slate-ink">
                        <span class="font-display text-base font-semibold">{{ $bucket['stage']->name }}</span>
                        @if ($bucket['count'])
                            <span class="ml-auto rounded-full bg-white/60 px-2 py-0.5 font-mono text-xs font-bold">{{ $bucket['count'] }}</span>
                        @endif
                    </div>

                    <div class="flex flex-col gap-2 p-2.5">
                        @forelse ($bucket['deals'] as $deal)
                            <x-customers.link :customer="$deal->customer" class="block rounded-lane bg-surface p-3 no-underline shadow-xs transition-shadow duration-300 hover:shadow-sm">
                                <div class="truncate text-sm font-medium text-ink">{{ $deal->customer->name }}</div>
                                <div class="mt-0.5 truncate text-xs text-muted">{{ $deal->title }}</div>
                                <div class="mt-2 flex items-center justify-between gap-2 text-xs text-muted">
                                    <span class="truncate">{{ $deal->stage_entered_at?->diffForHumans() }}</span>

                                    {{-- A figure read out of the conversation is a proposal and says
                                         so; only one somebody stated is shown as the deal's value. --}}
                                    @if ($deal->value_cents)
                                        <span @class(['shrink-0', 'text-faint italic' => ! $deal->hasStatedValue(), 'font-medium text-ink' => $deal->hasStatedValue()])>
                                            R$ {{ number_format($deal->value_cents / 100, 0, ',', '.') }}{{ $deal->hasStatedValue() ? '' : '?' }}
                                        </span>
                                    @endif
                                </div>
                            </x-customers.link>
                        @empty
                            <div class="py-3 text-center text-xs text-faint">Nenhum negócio nesta etapa.</div>
                        @endforelse
                    </div>
                </div>
            @endforeach
        </div>

    </div>
</x-layouts.layout>
