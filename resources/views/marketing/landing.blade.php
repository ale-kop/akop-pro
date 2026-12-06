<x-layouts.marketing :transparentNav="true">

    {{-- ============ HERO ============ --}}
    <header class="relative overflow-hidden bg-[linear-gradient(180deg,#2E7BF6_0%,#1B63E8_55%,#8FB8F5_100%)]">
        <div class="mx-auto max-w-4xl px-6 pt-32 text-center sm:pt-36">
            <div class="mx-auto mb-6 inline-flex items-center gap-2 rounded-full border border-white/30 bg-white/10 px-3.5 py-1.5 text-xs font-semibold uppercase tracking-[0.14em] text-white backdrop-blur">
                <span class="relative flex h-2 w-2">
                    <span class="absolute inline-flex h-full w-full animate-ping-sm rounded-full bg-white opacity-75"></span>
                    <span class="relative inline-flex h-2 w-2 rounded-full bg-white"></span>
                </span>
                AKOP Pro · Beta
            </div>

            <h1 class="text-[38px] font-bold leading-[1.1] tracking-[-0.02em] text-white sm:text-5xl md:text-[60px]">
                Você conversa.<br class="hidden sm:block"> Seu CRM se atualiza.
            </h1>
            <p class="mx-auto mt-6 max-w-xl text-[15px] leading-relaxed text-white/85">
                O AKOP Pro é um super agente que conhece o seu cliente inteiro. Ele acompanha o seu WhatsApp, transforma o que ficou combinado em tarefas, promessas e negócios, avisa quem está esfriando e monta a proposta já sabendo com quem está falando — da prospecção à renovação, sem você preencher formulário.
            </p>
            <a href="#waitlist" class="mt-8 inline-block rounded-full bg-black px-7 py-3.5 text-sm font-semibold text-white no-underline transition hover:bg-black/85">Entrar na lista de espera</a>
        </div>

        {{-- Dashboard mockup --}}
        <div class="mx-auto mt-14 max-w-5xl px-6">
            <div class="overflow-hidden rounded-t-2xl bg-white shadow-[0_30px_80px_-20px_rgba(10,40,110,.45)]">
                {{-- browser bar --}}
                <div class="flex items-center gap-3 border-b border-slate-200/70 bg-slate-50 px-4 py-2.5">
                    <div class="flex gap-1.5">
                        <span class="h-2.5 w-2.5 rounded-full bg-[#FF5F57]"></span>
                        <span class="h-2.5 w-2.5 rounded-full bg-[#FEBC2E]"></span>
                        <span class="h-2.5 w-2.5 rounded-full bg-[#28C840]"></span>
                    </div>
                    <div class="mx-auto w-64 rounded-md bg-white py-1 text-center text-[10px] text-slate-400 ring-1 ring-slate-200">app.akop.pro</div>
                </div>
                {{-- app bar --}}
                <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3">
                    <div class="flex items-center gap-2">
                        <span class="grid h-5 w-5 place-items-center rounded-full bg-m-blue text-[10px] font-bold text-white">A</span>
                        <span class="text-xs font-bold">AKOP Pro</span>
                    </div>
                    <ul class="hidden gap-6 text-[11px] font-medium text-slate-500 md:flex">
                        <li>Painel</li>
                        <li class="rounded-full bg-slate-100 px-2.5 py-1 text-slate-900">Clientes</li>
                        <li>Negócios</li><li>Alertas</li><li>Briefings</li>
                    </ul>
                    <div class="flex items-center gap-2">
                        <span class="grid h-6 w-6 place-items-center rounded-full bg-gradient-to-br from-m-blue to-m-violet text-[9px] font-bold text-white">MR</span>
                        <div class="hidden text-[10px] leading-tight sm:block"><p class="font-semibold">Marina R.</p><p class="text-slate-400">Consultora</p></div>
                    </div>
                </div>
                {{-- content --}}
                <div class="px-5 py-4">
                    <div class="mb-3 flex items-center justify-between">
                        <h3 class="text-base font-bold">Clientes</h3>
                        <span class="rounded-md bg-m-blue px-2.5 py-1 text-[10px] font-semibold text-white">+ Novo cliente</span>
                    </div>
                    <div class="grid grid-cols-1 gap-4 lg:grid-cols-[1.6fr_1fr]">
                        <div>
                            <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-4">
                                <div class="rounded-lg border border-slate-200 p-2.5"><p class="text-[11px] font-semibold">Ativos</p><p class="text-[9px] text-slate-400">142 clientes</p></div>
                                <div class="rounded-lg border border-slate-200 p-2.5"><p class="text-[11px] font-semibold">Esfriando</p><p class="text-[9px] text-slate-400">18 · ponto cego</p></div>
                                <div class="rounded-lg border border-slate-200 p-2.5"><p class="text-[11px] font-semibold">Para renovar</p><p class="text-[9px] text-slate-400">7 este mês</p></div>
                                <div class="rounded-lg border border-slate-200 p-2.5"><p class="text-[11px] font-semibold">Negócios</p><p class="text-[9px] text-slate-400">13 em aberto</p></div>
                            </div>
                            <p class="mt-4 text-[11px] font-semibold">Atividade recente</p>
                            <div class="mt-2 flex flex-wrap items-center gap-2 text-[10px]">
                                <span class="rounded bg-m-blue px-2 py-1 font-medium text-white">Todos</span>
                                <span class="text-slate-500">Sem contato</span>
                                <span class="text-slate-500">Aguardando</span>
                                <span class="ml-auto rounded border border-slate-200 px-2 py-1 text-slate-400">Buscar…</span>
                                <span class="rounded border border-slate-200 px-2 py-1 text-slate-400">Ordenar ▾</span>
                            </div>
                            <div class="mt-2 grid grid-cols-5 gap-2 border-b border-slate-100 pb-1.5 text-[9px] font-semibold text-slate-400">
                                <span>Cliente</span><span>Segmento</span><span>Último contato</span><span>Estágio</span><span>Sinal</span>
                            </div>
                            <div class="grid grid-cols-5 gap-2 py-2 text-[9px] text-slate-500">
                                <span>Marina Ribeiro</span><span>Clínica</span><span>há 74 dias</span><span>Ativo</span><span class="text-amber-500">Esfriando</span>
                            </div>
                            <div class="grid grid-cols-5 gap-2 border-t border-slate-100 py-2 text-[9px] text-slate-500">
                                <span>Studio Alpha</span><span>Agência</span><span>há 6 dias</span><span>Proposta</span><span class="text-emerald-500">Quente</span>
                            </div>
                        </div>
                        <div class="space-y-3">
                            <div class="rounded-lg border border-slate-200 p-3">
                                <p class="text-[11px] font-semibold">Saúde da carteira</p>
                                <div class="mt-3 flex justify-between text-[9px] text-slate-400"><span>12%</span><span>66%</span><span>22%</span></div>
                                <div class="mt-1 flex h-1.5 gap-0.5 overflow-hidden rounded-full">
                                    <span class="w-[12%] bg-orange-400"></span><span class="w-[66%] bg-emerald-300"></span><span class="w-[22%] bg-amber-300"></span>
                                </div>
                                <div class="mt-3 grid grid-cols-3 gap-1.5 text-[9px]">
                                    <div class="rounded border border-slate-200 p-1.5"><span class="text-orange-400">•</span> 18<br><span class="text-slate-400">Esfriando</span></div>
                                    <div class="rounded border border-slate-200 p-1.5"><span class="text-emerald-400">•</span> 142<br><span class="text-slate-400">Ativos</span></div>
                                    <div class="rounded border border-slate-200 p-1.5"><span class="text-amber-400">•</span> 7<br><span class="text-slate-400">Renovar</span></div>
                                </div>
                                <p class="mt-2 rounded bg-amber-50 p-2 text-[9px] leading-snug text-amber-700">⚠ 18 clientes sem contato há mais de 60 dias. Reative agora para não perder por esquecimento.</p>
                            </div>
                            <div class="rounded-lg bg-gradient-to-br from-[#4A8CF7] to-[#1B63E8] p-3 text-white">
                                <p class="text-[11px] font-semibold">Briefing IA · Marina R.</p>
                                <p class="mt-2 text-[9px] leading-snug text-white/85">Decide por número e não gosta de rodeio. Última compra há 3 meses, interesse em pacote de renovação. Sugerido: proposta direta, com o preço na primeira linha.</p>
                                <div class="mt-2 inline-flex items-center gap-1.5 rounded bg-white/15 px-2 py-1 text-[9px] font-semibold">Gerar proposta →</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Built for --}}
        <div class="bg-white pb-10 pt-8">
            <p class="text-center text-[11px] font-bold uppercase tracking-[0.18em] text-m-blue">Feito para times que vivem de relacionamento</p>
            <div class="mx-auto mt-6 flex max-w-5xl flex-wrap items-center justify-center gap-x-10 gap-y-4 px-6 text-slate-500">
                <span class="text-sm font-semibold tracking-widest">CLÍNICAS</span>
                <span class="text-sm font-semibold tracking-widest">CONSULTORIAS</span>
                <span class="text-sm font-semibold tracking-widest">AGÊNCIAS</span>
                <span class="text-sm font-semibold tracking-widest">IMOBILIÁRIAS</span>
                <span class="text-sm font-semibold tracking-widest">FREELANCERS</span>
                <span class="text-sm font-semibold tracking-widest">CORRETORES</span>
            </div>
        </div>
    </header>

    {{-- ============ ABOUT ============ --}}
    <section id="sobre" class="bg-white py-24">
        <div class="mx-auto max-w-6xl px-6 text-center">
            <p class="text-[11px] font-bold uppercase tracking-[0.18em] text-m-blue">Sobre</p>
            <h2 class="mx-auto mt-4 max-w-2xl text-4xl font-bold leading-tight tracking-[-0.02em] sm:text-[52px]">
                Um CRM que ninguém precisa preencher
            </h2>

            <div class="mt-20 grid gap-14 md:grid-cols-3">
                @foreach ([
                    ['icon' => 'chat-bubble-left-right', 'title' => 'A conversa vira registro', 'text' => 'Cada conversa do número conectado entra no histórico do cliente, e o que ficou combinado vira tarefa, promessa ou negócio — sem você digitar nada.'],
                    ['icon' => 'sparkles', 'title' => 'Um super agente', 'text' => 'Um agente só, com tudo o que se sabe de cada cliente no mesmo lugar. Briefing, follow-up e proposta saem da mesma memória, sem ninguém repassar resumo para ninguém.'],
                    ['icon' => 'shield-check', 'title' => 'Guardião do Cliente', 'text' => 'Vigia as promessas e o silêncio. Quando alguém começa a esfriar, ele te avisa antes de o cliente sumir, inclusive no ponto cego de 60 a 120 dias, onde os CRMs param de olhar.'],
                ] as $i => $col)
                    <div @class(['md:border-r md:border-slate-100' => $i < 2])>
                        <div class="mx-auto mb-8 grid h-20 place-items-center">
                            <div class="grid h-16 w-16 place-items-center rounded-full border border-dashed border-violet-300">
                                <span class="grid h-10 w-10 place-items-center rounded-full bg-gradient-to-br from-[#4A8CF7] to-[#1B63E8] text-white [&_svg]:h-5 [&_svg]:w-5">
                                    <x-dynamic-component :component="'heroicon-o-'.$col['icon']" />
                                </span>
                            </div>
                        </div>
                        <h3 class="text-lg font-bold">{{ $col['title'] }}</h3>
                        <p class="mx-auto mt-3 max-w-xs text-sm leading-relaxed text-m-muted">{{ $col['text'] }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- ============ SUPER AGENT ============ --}}
    <section id="super-agente" class="bg-white pb-24">
        <div class="mx-auto max-w-6xl px-6">
            <div class="grid items-center gap-12 rounded-3xl bg-gradient-to-br from-[#F3F1FA] to-[#EEF3FB] p-8 sm:p-14 lg:grid-cols-2">
                <div>
                    <p class="text-[11px] font-bold uppercase tracking-[0.18em] text-m-blue">Super agente</p>
                    <h2 class="mt-4 text-3xl font-bold leading-tight tracking-[-0.02em] sm:text-[44px]">Um agente só.<br>O cliente inteiro.</h2>
                    <p class="mt-5 text-sm leading-relaxed text-m-muted">
                        Muita empresa monta a IA igual ao organograma: uma ferramenta para o follow-up, outra para a proposta, outra para o atendimento. Parece organizado. Na prática, é aí que o dinheiro vaza:
                    </p>
                    <ul class="mt-5 space-y-3 text-sm text-slate-600">
                        @foreach ([
                            ['title' => 'O resumo perde o detalhe.', 'text' => 'Uma ferramenta passa um resumo para a outra, e o que o cliente falou no áudio fica pelo caminho.'],
                            ['title' => 'As regras se contradizem.', 'text' => 'Cada um põe a sua, e ninguém enxerga o conjunto.'],
                            ['title' => 'Cada camada é espera.', 'text' => 'A pergunta que passa por três lugares demora três vezes.'],
                        ] as $cost)
                            <li class="flex items-start gap-3">
                                <span class="mt-0.5 text-m-blue">→</span>
                                <span><strong class="text-m-ink">{{ $cost['title'] }}</strong> {{ $cost['text'] }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <p class="mt-6 text-sm leading-relaxed text-m-muted">
                        No AKOP Pro é uma máquina só. As especialidades entram na hora certa, todas partindo do mesmo histórico, do mesmo perfil e do que ficou combinado. E ele trabalha para você: nunca responde o seu cliente no seu lugar.
                    </p>
                    <p class="mt-4 text-sm font-semibold text-m-ink">Ninguém pergunta "quem é esse cliente mesmo?".</p>
                </div>

                {{-- One conversation, two specialties: the same context carries from the reminder to the proposal. --}}
                <div class="space-y-3 rounded-2xl bg-white p-5 shadow-sm">
                    <p class="text-[11px] font-semibold text-slate-400">WhatsApp · AKOP Pro</p>
                    <div class="max-w-[85%] rounded-2xl rounded-tl-sm bg-slate-100 p-3.5 text-[13px] leading-snug">
                        <p class="mb-1 text-[10px] font-bold uppercase tracking-wide text-m-blue">Guardião do Cliente</p>
                        O João disse que ia pensar. Faz 11 dias. Quer retomar com ele hoje?
                    </div>
                    <div class="ml-auto max-w-[75%] rounded-2xl rounded-tr-sm bg-m-blue p-3.5 text-[13px] leading-snug text-white">
                        Quero. Monta a proposta pra ele.
                    </div>
                    <div class="max-w-[85%] rounded-2xl rounded-tl-sm bg-slate-100 p-3.5 text-[13px] leading-snug">
                        <p class="mb-1 text-[10px] font-bold uppercase tracking-wide text-m-violet">Proposta</p>
                        Pronto. Ele decide por número e pediu parcelamento no dia 21, então coloquei 3x sem juros e o preço logo na primeira linha. Quer revisar antes de enviar?
                    </div>
                </div>
            </div>

            <p class="mx-auto mt-14 max-w-2xl text-center text-2xl font-medium leading-[1.35] tracking-[-0.02em] sm:text-3xl">
                Vendedor bom funciona assim.<br>
                <span class="text-slate-400">Não tem uma cabeça para proposta e outra para follow-up.</span>
                <span class="text-m-blue">É tudo uma máquina só.</span>
            </p>
        </div>
    </section>

    {{-- ============ PIPELINE ============ --}}
    <section id="esteira" class="bg-white pb-8">
        <div class="mx-auto max-w-4xl px-6 text-center">
            <p class="text-[11px] font-bold uppercase tracking-[0.18em] text-m-blue">A esteira comercial completa</p>
            <p class="mx-auto mt-4 max-w-xl text-sm leading-relaxed text-m-muted">
                Um CRM comum só sabe o que alguém digitou, e quase sempre para no fechamento. O AKOP Pro acompanha a conversa e cobre a esteira inteira — inclusive o trecho que ninguém acompanha.
            </p>
            <div class="mt-10 grid grid-cols-2 gap-3 sm:grid-cols-5">
                @foreach ([
                    ['label' => 'Prospecção', 'goal' => false],
                    ['label' => 'Proposta', 'goal' => false],
                    ['label' => 'Fechamento', 'goal' => false],
                    ['label' => 'Cliente ativo', 'goal' => false, 'note' => true],
                    ['label' => 'Renovação', 'goal' => true],
                ] as $s)
                    <div @class([
                        'rounded-2xl border p-4 text-sm font-semibold',
                        'border-slate-200 text-slate-600' => !$s['goal'],
                        'border-transparent bg-gradient-to-br from-[#4A8CF7] to-[#1B63E8] text-white' => $s['goal'],
                        'ring-2 ring-amber-300' => $s['note'] ?? false,
                    ])>
                        {{ $s['label'] }}
                        @if ($s['note'] ?? false)
                            <p class="mt-1 text-[10px] font-medium text-amber-500">Ponto cego · 60–120 dias</p>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- ============ THESIS ============ --}}
    <section class="bg-white py-20">
        <div class="mx-auto max-w-3xl px-6 text-center">
            <p class="text-2xl font-medium leading-[1.35] tracking-[-0.02em] sm:text-3xl">
                O cliente não vai embora por preço.<br>
                <span class="text-slate-400">Vai embora por</span>
                <span class="text-m-blue">esquecimento.</span>
            </p>
        </div>
    </section>

    {{-- ============ FEATURES ============ --}}
    <section id="funcionalidades" class="bg-white pb-24">
        <div class="mx-auto max-w-6xl px-6">
            <p class="text-center text-[11px] font-bold uppercase tracking-[0.18em] text-m-blue">Especialidades</p>
            <h2 class="mx-auto mt-4 max-w-2xl text-center text-4xl font-bold leading-tight tracking-[-0.02em] sm:text-[48px]">
                Uma especialidade para cada momento.<br>O mesmo cliente em todas.
            </h2>

            <div class="mt-16 grid gap-6 md:grid-cols-2">
                {{-- 01 --}}
                <article class="rounded-3xl bg-gradient-to-br from-[#FDF2EC] to-[#FBF6F1] p-8">
                    <div class="mb-10 w-56 rounded-xl bg-white p-4 shadow-sm">
                        <div class="flex items-center justify-between text-amber-500">
                            <span class="text-sm">⚠</span><span class="text-xs text-slate-300">↗</span>
                        </div>
                        <p class="mt-2 text-xs font-semibold">Disse que ia pensar</p>
                        <p class="mt-1 text-2xl font-bold">11 dias</p>
                        <p class="text-[10px] text-slate-400">João · sem resposta desde a proposta</p>
                    </div>
                    <p class="text-xs font-bold text-m-blue">01</p>
                    <h3 class="mt-2 text-xl font-bold">Guardião do Cliente</h3>
                    <p class="mt-3 text-sm leading-relaxed text-m-muted">Vigia o que cada lado prometeu e quem está esfriando: queda no ritmo de resposta, mudança de tom, tempo sem contato. O cliente disse que ia pensar e sumiu? O Guardião te lembra a tempo de reagir.</p>
                </article>

                {{-- 02 --}}
                <article class="rounded-3xl bg-gradient-to-br from-[#F3F1FA] to-[#F7F2F7] p-8">
                    <div class="mb-10 rounded-xl bg-white/80 p-4 shadow-sm">
                        <p class="text-xs font-semibold">Proposta · João Pereira</p>
                        <p class="mt-3 text-[10px] leading-snug text-slate-400">Combinado no WhatsApp · Perfil do cliente · Tom certo</p>
                        <div class="mt-3 space-y-1.5">
                            <div class="h-1.5 w-full rounded-full bg-slate-200"></div>
                            <div class="h-1.5 w-4/5 rounded-full bg-slate-200"></div>
                            <div class="h-1.5 w-3/5 rounded-full bg-violet-300"></div>
                        </div>
                    </div>
                    <p class="text-xs font-bold text-m-blue">02</p>
                    <h3 class="mt-2 text-xl font-bold">Proposta na conversa</h3>
                    <p class="mt-3 text-sm leading-relaxed text-m-muted">Peça a proposta no WhatsApp, no meio da conversa. Ela já sai com o que ficou combinado, no jeito que esse cliente gosta de ler, pronta para você revisar e enviar.</p>
                </article>

                {{-- 03 --}}
                <article class="rounded-3xl bg-gradient-to-br from-[#EDF7F3] to-[#F2F7F5] p-8">
                    <div class="mb-10 rounded-xl bg-white p-4 shadow-sm">
                        <p class="text-xs font-semibold">Perfil comportamental</p>
                        <div class="mt-3 flex flex-wrap gap-1.5 text-[10px]">
                            <span class="rounded-full bg-emerald-50 px-2 py-1 text-emerald-700">Decide por número</span>
                            <span class="rounded-full bg-amber-50 px-2 py-1 text-amber-700">Trava no prazo</span>
                            <span class="rounded-full bg-violet-50 px-2 py-1 text-violet-700">Prefere áudio</span>
                        </div>
                    </div>
                    <p class="text-xs font-bold text-m-blue">03</p>
                    <h3 class="mt-2 text-xl font-bold">Perfil comportamental</h3>
                    <p class="mt-3 text-sm leading-relaxed text-m-muted">Como o cliente decide, o que trava a compra e como ele prefere ser abordado, tirado das próprias conversas. Toda especialidade usa o mesmo perfil, então ninguém começa do zero.</p>
                </article>

                {{-- 04 --}}
                <article class="rounded-3xl bg-gradient-to-br from-[#F3F1FA] to-[#F7F2F7] p-8">
                    <div class="mb-10 rounded-xl bg-white/80 p-4 shadow-sm">
                        <p class="text-xs font-semibold">Briefing IA · 1 página</p>
                        <p class="mt-3 text-[10px] leading-snug text-slate-400">Perfil · Dores prováveis · Abordagem recomendada</p>
                        <div class="mt-3 space-y-1.5">
                            <div class="h-1.5 w-full rounded-full bg-slate-200"></div>
                            <div class="h-1.5 w-4/5 rounded-full bg-slate-200"></div>
                            <div class="h-1.5 w-3/5 rounded-full bg-violet-300"></div>
                        </div>
                    </div>
                    <p class="text-xs font-bold text-m-blue">04</p>
                    <h3 class="mt-2 text-xl font-bold">Briefing</h3>
                    <p class="mt-3 text-sm leading-relaxed text-m-muted">Antes da reunião, um dossiê de uma página: o que o cliente quer, o que ficou combinado e como abordar. Em linguagem de gente, sem jargão.</p>
                </article>

                {{-- 05 --}}
                <article class="rounded-3xl bg-gradient-to-br from-[#EEF3FB] to-[#E7F0FA] p-8">
                    <div class="mb-10 grid h-40 place-items-center rounded-xl bg-gradient-to-br from-[#6FA3F8] to-[#2E7BF6] p-4 text-white">
                        <div class="w-full rounded-lg bg-white/15 p-3 text-left">
                            <p class="text-[10px] font-semibold uppercase tracking-wide text-white/70">Follow-up sugerido</p>
                            <p class="mt-1.5 text-[11px] leading-snug">Oi Marina! Vi que faz um tempo desde o último pacote. Preparei uma condição especial de renovação pra você…</p>
                        </div>
                    </div>
                    <p class="text-xs font-bold text-m-blue">05</p>
                    <h3 class="mt-2 text-xl font-bold">Follow-up sob medida</h3>
                    <p class="mt-3 text-sm leading-relaxed text-m-muted">Com o contexto da conversa, a IA gera a mensagem ideal para WhatsApp ou e-mail — pronta para revisar e enviar, no seu tom.</p>
                </article>

                {{-- 06 --}}
                <article class="rounded-3xl bg-gradient-to-br from-[#EDF7F3] to-[#F2F7F5] p-8">
                    <div class="mb-10 rounded-xl bg-white p-4 shadow-sm">
                        <div class="flex items-center justify-between">
                            <p class="text-xs font-semibold">Vendas do mês</p><span class="text-xs text-emerald-500">↗ +12%</span>
                        </div>
                        <p class="mt-2 text-2xl font-bold">R$ 84,2k</p>
                        <p class="mt-2 rounded bg-slate-50 p-2 text-[10px] leading-snug text-slate-500">Alta puxada por 3 renovações reativadas via alerta de silêncio no fim do mês.</p>
                    </div>
                    <p class="text-xs font-bold text-m-blue">06</p>
                    <h3 class="mt-2 text-xl font-bold">Métricas explicadas</h3>
                    <p class="mt-3 text-sm leading-relaxed text-m-muted">Números traduzidos em narrativa com a causa provável, não só um gráfico para interpretar sozinho. Também: extração de negócios e busca semântica.</p>
                </article>
            </div>
        </div>
    </section>

    {{-- ============ SEND TO AKOP ============ --}}
    <section class="bg-white pb-24">
        <div class="mx-auto max-w-6xl px-6">
            <div class="grid items-center gap-10 rounded-3xl bg-gradient-to-br from-[#EEF3FB] to-[#F3F1FA] p-8 sm:grid-cols-2 sm:p-14">
                <div>
                    <div class="grid h-12 w-12 place-items-center rounded-xl bg-gradient-to-br from-[#4A8CF7] to-[#1B63E8] text-white [&_svg]:h-6 [&_svg]:w-6">
                        <x-heroicon-o-device-phone-mobile />
                    </div>
                    <h3 class="mt-5 text-3xl font-bold tracking-[-0.02em]">"Envia pro AKOP"</h3>
                    <p class="mt-3 text-sm leading-relaxed text-m-muted">
                        Além de acompanhar as conversas, o AKOP atende comandos no próprio WhatsApp. Você encaminha mensagens, links ou áudios e ele processa e categoriza — só o que você decide que é importante, sem virar lixo no CRM. Antes de cada reunião, ele manda um <strong class="text-m-ink">Briefing Flash</strong> direto no seu WhatsApp.
                    </p>
                </div>
                <ul class="space-y-3">
                    @foreach ([
                        'Ação por intenção — categoriza automaticamente o que você encaminha',
                        'Pergunte e registre por texto ou áudio, sem abrir o painel',
                        'Peça a proposta no meio da conversa, e ela já sabe com quem está falando',
                        'Briefing Flash antes de cada reunião',
                    ] as $item)
                        <li class="flex items-start gap-3 rounded-2xl bg-white p-4 text-sm text-slate-600 shadow-sm">
                            <span class="mt-0.5 grid h-6 w-6 shrink-0 place-items-center rounded-full bg-m-blue text-white [&_svg]:h-3.5 [&_svg]:w-3.5">
                                <x-heroicon-o-check />
                            </span>
                            {{ $item }}
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    </section>

    {{-- ============ TESTIMONIALS ============ --}}
    <section id="depoimentos" class="bg-white py-24">
        <div class="mx-auto max-w-6xl px-6">
            <p class="text-center text-[11px] font-bold uppercase tracking-[0.18em] text-m-blue">Depoimentos</p>
            <h2 class="mt-4 text-center text-4xl font-bold tracking-[-0.02em] sm:text-[48px]">O que dizem nossos beta testers</h2>

            <div class="mt-16 grid gap-6 md:grid-cols-3">
                @foreach ([
                    ['quote' => 'Antes, era planilha e mil conversas de WhatsApp soltas. Perdia cliente sem nem perceber. Agora o AKOP me avisa antes de o relacionamento esfriar.', 'name' => 'Marina R.', 'role' => 'Clínica de estética', 'initials' => 'MR', 'accent' => 'text-orange-300'],
                    ['quote' => 'O briefing de 1 página mudou minhas reuniões. Chego sabendo a dor do cliente e a próxima ação — sem gastar meia hora garimpando histórico.', 'name' => 'Caio J.', 'role' => 'Consultor', 'initials' => 'CJ', 'accent' => 'text-teal-300'],
                    ['quote' => 'O ponto cego dos 60–120 dias era exatamente onde eu perdia renovação. O alerta de silêncio recuperou contas que eu já dava como perdidas.', 'name' => 'Tatiana B.', 'role' => 'Agência de marketing', 'initials' => 'TB', 'accent' => 'text-violet-300'],
                ] as $t)
                    <figure class="rounded-3xl bg-slate-50 p-8">
                        <span class="text-4xl leading-none {{ $t['accent'] }}">&ldquo;</span>
                        <blockquote class="mt-4 text-[15px] leading-relaxed">{{ $t['quote'] }}</blockquote>
                        <figcaption class="mt-8 flex items-center gap-3">
                            <span class="grid h-10 w-10 place-items-center rounded-full bg-gradient-to-br from-m-blue to-m-violet text-xs font-bold text-white">{{ $t['initials'] }}</span>
                            <div class="text-sm"><p class="font-bold">{{ $t['name'] }}</p><p class="text-m-muted">{{ $t['role'] }}</p></div>
                        </figcaption>
                    </figure>
                @endforeach
            </div>
        </div>
    </section>

    {{-- ============ PLANS ============ --}}
    <section id="planos" class="bg-[linear-gradient(180deg,#DFF0FF_0%,#E8E6FF_45%,#F1E7FB_100%)] py-24">
        <div class="mx-auto max-w-6xl px-6">
            <p class="text-center text-[11px] font-bold uppercase tracking-[0.18em] text-m-blue">Planos</p>
            <h2 class="mx-auto mt-4 max-w-3xl text-center text-4xl font-bold leading-tight tracking-[-0.02em] sm:text-[48px]">
                Preço fixo por plano, com usuários ilimitados
            </h2>

            @php
                // The price follows how many WhatsApp numbers are connected, never the features: the
                // assistant answers from each of them, which is the cost that scales — not the people using
                // the web app. One number, two, five, then a flat price for each one past the fifth, which
                // the five-number plan carries as its own line rather than a card of its own.
                // The annual price is always the monthly one times ten, whatever the plan.
                $freeMonths = 2;
                $plans = [
                    ['name' => 'Solo', 'numbers' => '1 número de WhatsApp', 'monthly' => 99, 'extra' => null, 'featured' => false, 'pitch' => 'Para o profissional que toca a carteira sozinho.'],
                    ['name' => 'Dupla', 'numbers' => '2 números de WhatsApp', 'monthly' => 179, 'extra' => null, 'featured' => true, 'pitch' => 'Para quem divide a carteira com um sócio ou um vendedor.'],
                    ['name' => 'Equipe', 'numbers' => 'Até 5 números de WhatsApp', 'monthly' => 390, 'extra' => 69, 'featured' => false, 'pitch' => 'Para times que crescem: some quantos números precisar.'],
                ];
                $planFeatures = [
                    'Usuários ilimitados',
                    'Guardião do Cliente',
                    'Proposta na conversa',
                    'Perfil comportamental',
                    'Briefing inteligente',
                    'Follow-up sob medida',
                    'Negócios por cliente',
                    'Busca semântica',
                    '"Envia pro AKOP" via WhatsApp',
                    'Métricas explicadas',
                ];
            @endphp

            {{-- The monthly/annual switch is two radios and CSS: `:has()` on the group flips every price at once. --}}
            <div class="group/billing">
                <div class="mt-8 flex justify-center">
                    <div role="radiogroup" aria-label="Periodicidade da cobrança" class="flex rounded-full bg-white/70 p-1 text-sm font-medium">
                        <input type="radio" name="billing" id="billing-monthly" value="monthly" checked class="peer/monthly sr-only">
                        <label for="billing-monthly" class="cursor-pointer rounded-full px-5 py-2 transition peer-checked/monthly:bg-white peer-checked/monthly:shadow-sm peer-focus-visible/monthly:shadow-focus">Mensal</label>
                        <input type="radio" name="billing" id="billing-annual" value="annual" class="peer/annual sr-only">
                        <label for="billing-annual" class="cursor-pointer rounded-full px-5 py-2 transition peer-checked/annual:bg-white peer-checked/annual:shadow-sm peer-focus-visible/annual:shadow-focus">Anual <span class="text-m-blue">· {{ $freeMonths }} meses grátis</span></label>
                    </div>
                </div>

                <div class="mt-14 grid items-center gap-6 sm:grid-cols-2 lg:grid-cols-4">
                    @foreach ($plans as $plan)
                        <div class="rounded-3xl text-center {{ $plan['featured'] ? 'bg-gradient-to-b from-[#4A8CF7] to-[#0B4FD6] p-10 text-white shadow-[0_25px_60px_-15px_rgba(20,70,190,.5)]' : 'bg-white/70 p-8 backdrop-blur' }}">
                            <h3 class="text-xl font-bold">{{ $plan['name'] }}</h3>
                            <p class="mt-4 text-4xl font-bold">
                                <span class="group-has-[#billing-annual:checked]/billing:hidden">R${{ number_format($plan['monthly'], 0, ',', '.') }}<span class="text-base font-medium">/mês</span></span>
                                <span class="hidden group-has-[#billing-annual:checked]/billing:inline">R${{ number_format($plan['monthly'] * (12 - $freeMonths), 0, ',', '.') }}<span class="text-base font-medium">/ano</span></span>
                            </p>
                            <p class="invisible mt-1 text-xs font-semibold group-has-[#billing-annual:checked]/billing:visible {{ $plan['featured'] ? 'text-white/85' : 'text-m-blue' }}">{{ $freeMonths }} meses grátis</p>
                            <p class="mt-4 text-sm font-semibold">{{ $plan['numbers'] }}</p>
                            @if ($plan['extra'])
                                <p class="mt-1 text-sm font-semibold {{ $plan['featured'] ? 'text-white/85' : 'text-m-blue' }}">
                                    <span class="group-has-[#billing-annual:checked]/billing:hidden">+R${{ number_format($plan['extra'], 0, ',', '.') }}/mês</span><span class="hidden group-has-[#billing-annual:checked]/billing:inline">+R${{ number_format($plan['extra'] * (12 - $freeMonths), 0, ',', '.') }}/ano</span> por número a partir do 6º
                                </p>
                            @endif
                            <p class="mx-auto mt-2 max-w-xs text-sm {{ $plan['featured'] ? 'text-white/85' : 'text-m-muted' }}">{{ $plan['pitch'] }}</p>
                            <a href="#waitlist" class="mt-8 inline-block rounded-full px-7 py-3 text-sm font-semibold no-underline transition {{ $plan['featured'] ? 'bg-white text-m-blue-deep hover:bg-white/90' : 'border border-slate-300 hover:bg-white' }}">Entrar na lista</a>
                        </div>
                    @endforeach

                    {{-- Personalizado plan --}}
                    <div class="rounded-3xl bg-white/70 p-8 text-center backdrop-blur">
                        <h3 class="text-xl font-bold">Personalizado</h3>
                        <p class="mt-4 text-4xl font-bold">Sob<span class="text-base font-medium"> consulta</span></p>
                        <p class="mt-1 text-xs" aria-hidden="true">&nbsp;</p>
                        <p class="mt-4 text-sm font-semibold">Muitos números de WhatsApp</p>
                        <p class="mx-auto mt-2 max-w-xs text-sm text-m-muted">Para operações maiores, com necessidades específicas.</p>
                        <ul class="mt-5 space-y-2 text-sm">
                            <li>• Integrações dedicadas</li>
                            <li>• Onboarding e treinamento</li>
                            <li>• Suporte prioritário</li>
                        </ul>
                        <a href="mailto:contato@akop.pro?subject=Plano%20Personalizado%20AKOP%20Pro" class="mt-8 inline-block rounded-full border border-slate-300 px-7 py-3 text-sm font-semibold no-underline transition hover:bg-white">Falar com a gente</a>
                    </div>
                </div>
            </div>

            <div class="mx-auto mt-14 max-w-3xl text-center">
                <p class="text-[11px] font-bold uppercase tracking-[0.15em]">Todos os planos incluem</p>
                <ul class="mt-5 flex flex-wrap justify-center gap-x-7 gap-y-2.5 text-sm">
                    @foreach ($planFeatures as $feature)
                        <li>• {{ $feature }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    </section>

    {{-- ============ FAQ ============ --}}
    <section id="faq" class="bg-white py-24">
        <div class="mx-auto max-w-3xl px-6">
            <p class="text-center text-[11px] font-bold uppercase tracking-[0.18em] text-m-blue">FAQ</p>
            <h2 class="mt-4 text-center text-4xl font-bold tracking-[-0.02em] sm:text-[48px]">Perguntas frequentes</h2>

            <div class="mt-12 divide-y divide-slate-100">
                @foreach ([
                    ['q' => 'O que é o super agente?', 'a' => 'É um agente só, com tudo o que o AKOP sabe de cada cliente no mesmo lugar. Em vez de uma ferramenta para o follow-up, outra para a proposta e outra para o briefing, cada uma com um pedaço da história, ele chama a especialidade que o momento pede (Guardião do Cliente, Proposta, Briefing), e todas partem do mesmo histórico, do mesmo perfil e do que ficou combinado. Ele trabalha para você e não responde o seu cliente no seu lugar.', 'open' => false],
                    ['q' => 'Preciso preencher alguma coisa no CRM?', 'a' => 'Não para ele andar. Com o número conectado, as conversas entram no histórico do cliente e o que ficou combinado vira tarefa, promessa ou negócio — sem cadastro, sem estágio para arrastar, sem anotação. Você revisa, corrige ou apaga quando quiser, e se algo aconteceu fora do WhatsApp (uma ligação, por exemplo) basta contar ao assistente, por texto ou áudio, que ele registra.', 'open' => false],
                    ['q' => 'Em quanto tempo consigo começar a usar?', 'a' => 'Em minutos. Você cria a conta, conecta o seu WhatsApp e o AKOP começa a montar os briefings e a monitorar quem está esfriando. As conversas dos últimos 90 dias que já estão no celular vêm junto, a não ser que a sua organização decida não importá-las.', 'open' => false],
                    ['q' => 'Como funciona a integração com o WhatsApp?', 'a' => 'Você conecta o seu WhatsApp, o normal ou o Business, do mesmo jeito: como um aparelho conectado, igual ao WhatsApp Web, com um QR Code ou um código, sem precisar de conta no Facebook. E continua usando o WhatsApp do jeito de sempre, no celular. O AKOP lê as conversas e transforma o que ficou combinado em tarefas e promessas, para nenhum cliente ficar no vácuo. Também dá para perguntar ao assistente, no próprio WhatsApp: "o que combinei com a Sofia?". A conexão só lê: nunca envia mensagens, nunca marca nada como lido e nunca mostra você como online. Ela não é oficial do WhatsApp, e a tela de conexão explica esse risco antes de você aceitar.', 'open' => true],
                    ['q' => 'O AKOP lê todas as minhas conversas?', 'a' => 'As conversas do WhatsApp que você conecta chegam ao AKOP — é assim que o CRM se preenche sozinho. Na conexão você marca as conversas pessoais, como família e amigos, e elas ficam de fora agora e depois; qualquer outra pode ser marcada como pessoal mais tarde. Grupos, Status e listas de transmissão nunca entram. Trazer as conversas que já estavam no celular é uma decisão da sua organização.', 'open' => false],
                    ['q' => 'Como funciona o preço?', 'a' => 'O preço depende só de quantos números de WhatsApp você conecta: R$'.$plans[0]['monthly'].' por mês com um número, R$'.$plans[1]['monthly'].' com dois, R$'.$plans[2]['monthly'].' com até cinco e R$'.$plans[2]['extra'].' por mês a mais para cada número a partir do sexto. Não cobramos por usuário — o time inteiro pode acessar. No plano anual você paga '.(12 - $freeMonths).' meses e usa 12, inclusive em cada número adicional. Não há custo por mensagem: o AKOP só lê o seu WhatsApp e nunca envia nada por ele.', 'open' => false],
                    ['q' => 'As sugestões da IA são confiáveis?', 'a' => 'Briefings, alertas, mensagens e propostas são recomendações pensadas para passar pela sua revisão antes do envio. As tarefas e promessas que o AKOP cria a partir das conversas podem ser apagadas por você. A IA acelera o trabalho; a palavra final é sempre sua.', 'open' => false],
                    ['q' => 'Meus dados estão seguros?', 'a' => 'Sim. Tratamos dados em conformidade com a LGPD: os dados de cada organização ficam isolados das demais, o processamento depende da sua autorização e o compartilhamento se restringe aos provedores necessários à operação. Não vendemos dados pessoais.', 'link' => [route('marketing.privacy'), 'Leia a Política de Privacidade'], 'open' => false],
                ] as $f)
                    <details @class(['group', 'py-5' => !$f['open'], 'rounded-2xl bg-slate-50 p-5' => $f['open']]) @if($f['open']) open @endif>
                        <summary class="flex cursor-pointer list-none items-center justify-between text-[15px] font-semibold">
                            {{ $f['q'] }}
                            <span class="text-xl text-slate-400 group-open:hidden">+</span>
                            <span class="hidden text-xl text-slate-400 group-open:inline">−</span>
                        </summary>
                        <p class="mt-3 text-sm leading-relaxed text-m-muted">
                            {{ $f['a'] }}
                            @isset($f['link'])
                                <a href="{{ $f['link'][0] }}" class="font-semibold text-m-blue no-underline hover:underline">{{ $f['link'][1] }}</a>.
                            @endisset
                        </p>
                    </details>
                @endforeach
            </div>
        </div>
    </section>

    {{-- ============ CTA / WAITLIST ============ --}}
    <section id="waitlist" class="relative overflow-hidden bg-[linear-gradient(180deg,#2E7BF6_0%,#1B63E8_100%)] py-24 text-center text-white">
        <div class="mx-auto max-w-2xl px-6">
            <p class="text-[11px] font-bold uppercase tracking-[0.18em] text-white/70">Lançamento em breve</p>
            <h2 class="mt-4 text-4xl font-bold leading-tight tracking-[-0.02em] sm:text-[52px]">Seja avisado quando<br>o AKOP Pro abrir</h2>
            <p class="mx-auto mt-5 max-w-lg text-[15px] text-white/85">Entre na lista de espera com seu nome e e-mail — sem spam, só o aviso de lançamento.</p>

            <form id="waitlist-form" novalidate class="mx-auto mt-8 max-w-md space-y-3 text-left">
                @csrf
                
                    <x-forms.input id="waitlist-name" name="name" placeholder="Seu nome" icon="user" class="border-transparent bg-transparent shadow-none" />
                
                
                    <x-forms.input id="waitlist-email" type="email" name="email" placeholder="voce@empresa.com" icon="envelope" class="border-transparent bg-transparent shadow-none" />
                

                <x-forms.button data-ak-ajax="waitlist-form" data-ak-action="{{ route('waitlist.store') }}"
                    class="w-full !h-12 !rounded-full !bg-black !text-white shadow-lg hover:!bg-black/85">
                    Entrar na lista de espera
                </x-forms.button>
            </form>
            <p class="mt-4 text-xs text-white/70">Já tem conta? <a href="{{ route('login.create') }}" class="font-semibold text-white underline-offset-2 hover:underline">Entrar</a></p>
        </div>
    </section>

</x-layouts.marketing>
