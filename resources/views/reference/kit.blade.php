<x-layouts.layout title="Componentes">

    {{--
        The live showcase of the real components — every control below is the
        same Blade component the app renders, not a copy of its markup. That is
        the whole point of the page: a gallery written in HTML drifts from the
        components it illustrates without anything failing, and this one cannot.

        The design scale applies here like anywhere else (text-lg, p-card,
        rounded-card — see CLAUDE.md). The preserved mockups under
        `reference/{clientes,components}` are the ones that deliberately do not.
    --}}

    <div class="mb-10">
        <div class="font-mono text-xs uppercase tracking-[0.09em] text-accent">Referência de UI</div>
        <h1 class="mt-2 font-display text-2xl font-semibold tracking-[-0.02em] text-ink">Componentes</h1>
        <p class="mt-2 max-w-[62ch] text-base text-muted">
            Inventário dos componentes Blade do AKOP Pro — <code class="font-mono text-sm">x-forms.*</code> e os que
            vivem fora do formulário. Mesmos tokens, tipografia e comportamento do app: o que você vê aqui é o
            componente, não uma cópia dele.
        </p>
    </div>

    @php
        $card = 'rounded-card border border-line bg-surface p-card';
        $tag = 'font-mono text-xs font-bold text-accent bg-accent-soft border border-accent-line rounded-md px-[7px] py-0.5';
        $head = 'mb-4 flex items-center gap-2.5 flex-wrap';
    @endphp

    {{-- 01 · CAMPOS DE TEXTO --}}
    <section class="mt-4">
        <div class="mb-4 flex items-baseline gap-3">
            <span class="font-mono text-xs text-faint">01</span>
            <x-section-title>Campos de texto</x-section-title>
        </div>
        <div class="grid gap-4 md:grid-cols-2">
            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.input</span><span class="text-sm font-semibold text-ink">Input + ícone + prefixo</span></div>
                <div class="flex flex-col gap-3.5">
                    <x-forms.field label="Razão social">
                        <x-forms.input placeholder="Ex.: Aklimar Distribuidora Ltda." />
                    </x-forms.field>
                    <x-forms.field label="E-mail">
                        <x-forms.input type="email" icon="envelope" placeholder="voce@empresa.example" />
                    </x-forms.field>
                    <x-forms.field label="Valor estimado">
                        <x-forms.input prefix="R$" data-ak-mask="money" placeholder="0,00" />
                    </x-forms.field>
                </div>
            </div>

            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">estados</span><span class="text-sm font-semibold text-ink">Erro · sucesso · desabilitado</span></div>
                <div class="flex flex-col gap-3.5">
                    <x-forms.field label="Erro" error="Informe um e-mail válido.">
                        <x-forms.input state="error" value="empresa.com" />
                    </x-forms.field>
                    <x-forms.field label="Sucesso">
                        <x-forms.input state="success" value="carla@akafarma.example" />
                    </x-forms.field>
                    <x-forms.field label="Desabilitado">
                        <x-forms.input state="disabled" value="CNPJ herdado do grupo" />
                    </x-forms.field>
                </div>
            </div>

            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.textarea</span><span class="text-sm font-semibold text-ink">Textarea</span></div>
                <x-forms.field label="Nota interna">
                    <x-forms.textarea placeholder="Registre o contexto da conta…" />
                </x-forms.field>
                <x-forms.hint class="mt-2">x-forms.hint — texto de apoio abaixo do campo.</x-forms.hint>
            </div>

            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.input-group</span><span class="text-sm font-semibold text-ink">Campo com ação colada</span></div>
                <p class="mb-4 -mt-2 text-sm text-muted">Um controle e um <code class="font-mono text-xs">x-forms.button</code> dentro: o grupo remove as bordas que se encontram.</p>
                <x-forms.field label="Convidar por e-mail">
                    <x-forms.input-group>
                        <x-forms.input type="email" placeholder="pessoa@empresa.example" />
                        <x-forms.button type="button">Convidar</x-forms.button>
                    </x-forms.input-group>
                </x-forms.field>

                {{-- x-forms.field já emite o rótulo; o componente avulso é para
                     quando o campo não está dentro de um field. --}}
                <div class="mt-4">
                    <x-forms.label for="kit-cnpj">CNPJ (x-forms.label avulso)</x-forms.label>
                    <x-forms.input id="kit-cnpj" data-ak-mask="cnpj" placeholder="00.000.000/0000-00" />
                </div>
            </div>

            <div class="{{ $card }} md:col-span-2">
                <div class="{{ $head }}"><span class="{{ $tag }}">data-ak-mask</span><span class="text-sm font-semibold text-ink">Máscaras</span></div>
                <p class="mb-4 -mt-2 text-sm text-muted">Um atributo em qualquer <code class="font-mono text-xs">x-forms.input</code> (ou <code class="font-mono text-xs">mask</code> no <code class="font-mono text-xs">x-forms.inline-edit</code>). O servidor recebe a pontuação e a remove onde importa.</p>
                <div class="grid gap-3.5 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ([
                        ['phone', 'Telefone', '(20) 99999-8888'],
                        ['whatsapp', 'WhatsApp (com DDI)', '+55 (20) 99999-8888'],
                        ['cpf', 'CPF', '000.000.000-00'],
                        ['cnpj', 'CNPJ', '00.000.000/0000-00'],
                        ['document', 'CPF ou CNPJ', 'CPF ou CNPJ'],
                        ['cep', 'CEP', '00000-000'],
                        ['date', 'Data (campo de texto)', 'dd/mm/aaaa'],
                        ['time', 'Horário (campo de texto)', 'hh:mm'],
                        ['money', 'Valor', '0,00'],
                    ] as [$mask, $label, $placeholder])
                        <x-forms.field :label="$label">
                            <x-forms.input data-ak-mask="{{ $mask }}" placeholder="{{ $placeholder }}" />
                        </x-forms.field>
                    @endforeach
                </div>
            </div>
        </div>
    </section>

    {{-- 02 · BOTÕES --}}
    <section class="mt-10">
        <div class="mb-4 flex items-baseline gap-3">
            <span class="font-mono text-xs text-faint">02</span>
            <x-section-title>Botões</x-section-title>
        </div>
        <div class="grid gap-4 md:grid-cols-2">
            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.button</span><span class="text-sm font-semibold text-ink">Variantes</span></div>
                <div class="flex flex-wrap items-center gap-2.5">
                    <x-forms.button type="button"><x-heroicon-o-check class="size-icon" />Salvar cliente</x-forms.button>
                    <x-forms.button type="button" variant="ghost">Cancelar</x-forms.button>
                    <x-forms.button type="button" variant="icon" aria-label="Ligar"><x-heroicon-o-phone class="size-icon" /></x-forms.button>
                    <x-forms.button type="button" variant="danger"><x-heroicon-o-trash class="size-icon" />Excluir</x-forms.button>
                </div>
            </div>
            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">loading</span><span class="text-sm font-semibold text-ink">Spinner (clique)</span></div>
                <div class="flex flex-wrap items-center gap-2.5">
                    <x-forms.button type="button" data-ak-demo-spin>Salvar (demo)</x-forms.button>
                    <span class="text-xs text-muted">o círculo animado é o padrão do projeto</span>
                </div>
            </div>
        </div>
    </section>

    {{-- 03 · SELEÇÃO --}}
    <section class="mt-10">
        <div class="mb-4 flex items-baseline gap-3">
            <span class="font-mono text-xs text-faint">03</span>
            <x-section-title>Seleção</x-section-title>
        </div>
        <div class="grid gap-4 md:grid-cols-2">
            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.radio-group</span><span class="text-sm font-semibold text-ink">Radio</span></div>
                <x-forms.radio-group>
                    <x-forms.radio name="origem" value="indicacao" checked label="Indicação" description="Chegou por outro cliente" />
                    <x-forms.radio name="origem" value="inbound" label="Inbound" description="Preencheu um formulário no site" />
                    <x-forms.radio name="origem" value="outbound" label="Outbound" description="Prospecção ativa do time" />
                </x-forms.radio-group>
            </div>

            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.checkbox</span><span class="text-sm font-semibold text-ink">Checkbox</span></div>
                <div class="flex flex-col gap-2.5">
                    <x-forms.checkbox name="cadencia" checked label="Adicionar à cadência automática" description="Follow-ups por e-mail e WhatsApp" />
                    <x-forms.checkbox name="fogueira" label="Avisar a equipe na Fogueira" description="Publica o cadastro no feed do time" />
                    <x-forms.checkbox name="termos" checked inline label="Li e aceito os termos" />
                </div>
            </div>

            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.switch</span><span class="text-sm font-semibold text-ink">Toggle</span></div>
                <div class="flex flex-col gap-3">
                    <x-forms.switch name="email_notif" checked label="Notificações por e-mail" />
                    <x-forms.switch name="resumo" label="Resumo semanal do copiloto" />
                </div>
            </div>

            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.segmented</span><span class="text-sm font-semibold text-ink">Segmented</span></div>
                <div class="flex flex-col gap-3">
                    <x-forms.segmented active="tl" :options="[
                        ['value' => 'tl', 'label' => 'Linha do tempo'],
                        ['value' => 'lista', 'label' => 'Lista'],
                    ]" />
                    <x-forms.segmented active="7d" :options="[
                        ['value' => '7d', 'label' => '7 dias'],
                        ['value' => '30d', 'label' => '30 dias'],
                        ['value' => 'trim', 'label' => 'Trimestre'],
                    ]" />
                </div>
            </div>

            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.tag-toggle</span><span class="text-sm font-semibold text-ink">Tags (múltipla)</span></div>
                <x-forms.tag-toggle name="tags" :selected="['quente']" :options="[
                    ['value' => 'quente', 'label' => 'Quente'],
                    ['value' => 'prioridade', 'label' => 'Prioridade'],
                    ['value' => 'recorrente', 'label' => 'Recorrente'],
                    ['value' => 'abm', 'label' => 'ABM'],
                    ['value' => 'indicacao', 'label' => 'Indicação'],
                    ['value' => 'enterprise', 'label' => 'Enterprise'],
                ]" />
            </div>

            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.swatch</span><span class="text-sm font-semibold text-ink">Cor</span></div>
                <p class="mb-4 -mt-2 text-sm text-muted">Um chip de cor para escolher — a cor de fundo, no menu da conta, e a cor de cada coluna da agenda. A cor e o gancho do script vêm de fora; <code class="font-mono text-xs">data-selected</code> desenha o anel e o check.</p>
                <div class="flex flex-wrap gap-[9px]">
                    @foreach (App\Enums\LaneColor::cases() as $color)
                        <x-forms.swatch :label="$color->label()" :selected="$loop->first" class="{{ $color->swatch() }}" />
                    @endforeach
                </div>
            </div>
        </div>
    </section>

    {{-- 04 · SELECTS & OUTROS --}}
    <section class="mt-10">
        <div class="mb-4 flex items-baseline gap-3">
            <span class="font-mono text-xs text-faint">04</span>
            <x-section-title>Selects &amp; outros</x-section-title>
        </div>
        <div class="grid gap-4 md:grid-cols-2">
            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.select</span><span class="text-sm font-semibold text-ink">Select nativo</span></div>
                <x-forms.field label="Origem">
                    <x-forms.select>
                        <option>Indicação</option>
                        <option>Inbound</option>
                        <option>Outbound</option>
                        <option>Evento</option>
                        <option>Parceiro</option>
                    </x-forms.select>
                </x-forms.field>
            </div>

            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.stepper</span><span class="text-sm font-semibold text-ink">Quantidade</span></div>
                <x-forms.stepper name="qtd" :value="1" :min="0" />
            </div>

            <div class="{{ $card }} md:col-span-2">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.file</span><span class="text-sm font-semibold text-ink">Upload de arquivo</span></div>
                <x-forms.file name="anexo" accept=".pdf,.docx,.xlsx" />
            </div>
        </div>
    </section>

    {{-- 05 · SMART SELECT --}}
    <section class="mt-10">
        <div class="mb-4 flex items-baseline gap-3">
            <span class="font-mono text-xs text-faint">05</span>
            <x-section-title>Smart select</x-section-title>
        </div>
        <div class="grid gap-4 md:grid-cols-2">
            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.smart-select</span><span class="text-sm font-semibold text-ink">Único · com busca</span></div>
                <p class="mb-4 -mt-2 text-sm text-muted">Muitas opções: abre um painel com busca embutida e teclado (↑ ↓ Enter, Esc).</p>
                <div class="flex flex-col gap-3.5">
                    <x-forms.field label="Setor">
                        <x-forms.smart-select name="setor" placeholder="Selecione o setor" search-placeholder="Buscar setor…"
                            :options="[
                                ['value' => 'farma', 'label' => 'Distribuição farmacêutica'],
                                ['value' => 'health', 'label' => 'Healthtech'],
                                ['value' => 'varejo', 'label' => 'Varejo'],
                                ['value' => 'industria', 'label' => 'Indústria'],
                                ['value' => 'b2b', 'label' => 'Serviços B2B'],
                                ['value' => 'log', 'label' => 'Logística'],
                                ['value' => 'cosmeticos', 'label' => 'Cosméticos'],
                                ['value' => 'alimentos', 'label' => 'Alimentos e bebidas'],
                                ['value' => 'educacao', 'label' => 'Educação'],
                                ['value' => 'financeiro', 'label' => 'Financeiro'],
                            ]" />
                    </x-forms.field>
                    <x-forms.field label="Etapa (com marcador de cor)">
                        <x-forms.smart-select name="etapa" placeholder="Selecione a etapa" search-placeholder="Buscar etapa…" :selected="['proposta']"
                            :options="[
                                ['value' => 'lead', 'label' => 'Lead', 'dot' => '#a2a8b2'],
                                ['value' => 'qual', 'label' => 'Qualificação', 'dot' => '#2466c9'],
                                ['value' => 'proposta', 'label' => 'Proposta', 'dot' => '#3c8bbe'],
                                ['value' => 'negoc', 'label' => 'Negociação', 'dot' => '#c77a17'],
                                ['value' => 'fechado', 'label' => 'Fechado', 'dot' => '#1f9d6b'],
                            ]" />
                    </x-forms.field>
                </div>
            </div>

            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.smart-select :multiple</span><span class="text-sm font-semibold text-ink">Múltiplo · com chips</span></div>
                <p class="mb-4 -mt-2 text-sm text-muted">Chips no campo, busca embutida, Backspace remove o último.</p>
                <div class="flex flex-col gap-3.5">
                    <x-forms.field label="Responsáveis">
                        <x-forms.smart-select multiple name="responsaveis" placeholder="Adicionar responsáveis…" search-placeholder="Buscar pessoa…" :selected="['ms', 'rl']"
                            :options="[
                                ['value' => 'ms', 'label' => 'Marina Souza', 'initials' => 'MS'],
                                ['value' => 'rl', 'label' => 'Rafael Lima', 'initials' => 'RL'],
                                ['value' => 'jr', 'label' => 'Júlia Reis', 'initials' => 'JR'],
                                ['value' => 'ba', 'label' => 'Bruno Alves', 'initials' => 'BA'],
                                ['value' => 'cn', 'label' => 'Camila Nunes', 'initials' => 'CN'],
                                ['value' => 'dp', 'label' => 'Diego Prado', 'initials' => 'DP'],
                            ]" />
                    </x-forms.field>
                    <x-forms.field label="Tags">
                        <x-forms.smart-select multiple name="tags" placeholder="Buscar e adicionar tags…" search-placeholder="Buscar tag…" :selected="['quente']"
                            :options="[
                                ['value' => 'quente', 'label' => 'Quente'],
                                ['value' => 'prioridade', 'label' => 'Prioridade'],
                                ['value' => 'recorrente', 'label' => 'Recorrente'],
                                ['value' => 'abm', 'label' => 'ABM'],
                                ['value' => 'indicacao', 'label' => 'Indicação'],
                                ['value' => 'enterprise', 'label' => 'Enterprise'],
                                ['value' => 'inbound', 'label' => 'Inbound'],
                                ['value' => 'parceiro', 'label' => 'Parceiro'],
                            ]" />
                    </x-forms.field>
                </div>
            </div>
        </div>
    </section>

    {{-- 06 · EDIÇÃO INLINE --}}
    <section class="mt-10">
        <div class="mb-4 flex items-baseline gap-3">
            <span class="font-mono text-xs text-faint">06</span>
            <x-section-title>Edição inline</x-section-title>
        </div>
        <p class="mb-4 max-w-[62ch] text-sm text-muted">
            O jeito de editar um dado onde ele é lido — a ficha do cliente e o cabeçalho da organização usam este
            componente no lugar de um formulário à parte. Clique no texto: ele vira um campo com confirmar e cancelar
            (Esc também cancela). Confirmar passa pelo fluxo normal de <code class="font-mono text-xs">data-ak-ajax</code>,
            então validação, toast e barra de mensagem se comportam como em qualquer outro salvamento.
            <strong class="font-semibold text-ink">Aqui nada é salvo</strong> — o endereço de demonstração só responde.
        </p>
        <div class="grid gap-4 md:grid-cols-2">
            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.inline-edit</span><span class="text-sm font-semibold text-ink">Com valor</span></div>
                <x-forms.inline-edit
                    name="nome"
                    value="Aklimar Distribuidora"
                    form-id="kit-inline-name-form"
                    :action="route('reference.kit.demo')"
                    aria-label="Editar nome"
                    class="font-display text-lg font-semibold text-ink sm:items-start" />
            </div>

            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">placeholder</span><span class="text-sm font-semibold text-ink">Vazio</span></div>
                {{-- Um valor vazio mostra o placeholder no lugar: um span sem
                     texto não tem largura, e um campo em que ninguém consegue
                     clicar é um campo que ninguém preenche. --}}
                <x-forms.inline-edit
                    name="telefone"
                    type="tel"
                    value=""
                    placeholder="Adicionar telefone"
                    form-id="kit-inline-phone-form"
                    :action="route('reference.kit.demo')"
                    aria-label="Editar telefone"
                    class="text-base text-body sm:items-start" />
            </div>
        </div>
    </section>

    {{-- 07 · AVATAR --}}
    <section class="mt-10">
        <div class="mb-4 flex items-baseline gap-3">
            <span class="font-mono text-xs text-faint">07</span>
            <x-section-title>Avatar</x-section-title>
        </div>
        <div class="grid gap-4 md:grid-cols-2">
            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.avatar</span><span class="text-sm font-semibold text-ink">Seletor de foto</span></div>
                <p class="mb-6 -mt-2 text-sm text-muted">Iniciais enquanto não há foto; a câmera aparece no hover. Passe o mouse para ver o hint.</p>
                <div class="flex flex-wrap items-start justify-center gap-10 pb-8">
                    <x-forms.avatar name="kit_avatar_vazio" initials="MS" hint="PNG, JPG ou WebP, até 2 MB." />
                    <x-forms.avatar name="kit_avatar_foto" initials="AK" :src="asset('img/logo-akop-icon-lg.png')" />
                </div>
            </div>

            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-avatar</span><span class="text-sm font-semibold text-ink">Somente leitura</span></div>
                <p class="mb-6 -mt-2 text-sm text-muted">O mesmo círculo sem upload — lista de equipe, ficha do cliente, cabeçalho. Tamanho e escala vêm de fora, por classe.</p>
                <div class="flex flex-wrap items-center gap-4">
                    <x-avatar initials="MS" class="h-7 w-7 text-hdr-xs" />
                    <x-avatar initials="RL" class="h-10 w-10 text-sm" />
                    <x-avatar initials="JR" class="h-14 w-14 text-lg" />
                    <x-avatar :src="asset('img/logo-akop-icon-lg.png')" initials="AK" class="h-14 w-14 text-lg" />
                </div>
            </div>
        </div>
    </section>

    {{-- 08 · FORA DO FORMULÁRIO --}}
    <section class="mt-10">
        <div class="mb-4 flex items-baseline gap-3">
            <span class="font-mono text-xs text-faint">08</span>
            <x-section-title>Fora do formulário</x-section-title>
        </div>
        <div class="grid gap-4 md:grid-cols-2">
            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-section-title</span><span class="text-sm font-semibold text-ink">Título de seção</span></div>
                <p class="mb-4 -mt-2 text-sm text-muted">
                    O título de qualquer seção de uma página de leitura — inclusive os oito desta aqui. Traço de marca-texto,
                    sem fundo próprio: o único momento em que ele ganha preenchimento é o
                    <code class="font-mono text-xs">animate-section-flash</code> de quem escolhe a seção em "Nesta página".
                </p>
                <x-section-title>Contato</x-section-title>
                <p class="mt-3 text-sm text-body">
                    Uma seção termina e a próxima começa com um título e espaço vertical — nunca com uma borda em volta.
                </p>
            </div>

            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">pílulas</span><span class="text-sm font-semibold text-ink">Fatos pequenos</span></div>
                <p class="mb-4 -mt-2 text-sm text-muted">Ganho/perda, etapa, estado: pílula preenchida com o token semântico, nunca uma caixa de largura inteira.</p>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="rounded-full bg-good-soft px-2.5 py-1 text-xs font-semibold text-good">Ganho</span>
                    <span class="rounded-full bg-bad-soft px-2.5 py-1 text-xs font-semibold text-bad">Perdido</span>
                    <span class="rounded-full bg-hot-soft px-2.5 py-1 text-xs font-semibold text-hot">Atenção</span>
                    <span class="rounded-full bg-accent-soft px-2.5 py-1 text-xs font-semibold text-accent">Proposta</span>
                </div>
            </div>
        </div>
    </section>

    @pushOnce('scripts')
        <script>
            // demo do estado de loading — mostra o spinner por 1.5s
            document.addEventListener('click', (e) => {
                const btn = e.target.closest('[data-ak-demo-spin]')
                if (!btn) return
                const label = btn.querySelector('[data-label]')
                const spinner = btn.querySelector('[data-spinner]')
                btn.disabled = true
                label.classList.add('opacity-0')
                spinner.classList.remove('opacity-0')
                setTimeout(() => {
                    btn.disabled = false
                    label.classList.remove('opacity-0')
                    spinner.classList.add('opacity-0')
                }, 1500)
            })
        </script>
    @endPushOnce
    {{-- 09 · MENU SUSPENSO --}}
    <section class="mt-10">
        <div class="mb-4 flex items-baseline gap-3">
            <span class="font-mono text-xs text-faint">09</span>
            <x-section-title>Menu suspenso</x-section-title>
        </div>
        <p class="mb-4 max-w-[62ch] text-sm text-muted">
            Um botão que abre uma lista de ações — o "Opções" da marca da organização, na tela inicial, é este
            componente. O painel é um <code class="font-mono text-xs">popover</code> nativo: não é cortado por um
            contêiner com <code class="font-mono text-xs">overflow-hidden</code> e fecha ao clicar fora ou com Esc.
            Cada linha é um link, o rótulo de um campo de arquivo ou uma ação AJAX.
            <strong class="font-semibold text-ink">Aqui nada é salvo.</strong>
        </p>
        <div class="grid gap-4 md:grid-cols-2">
            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.dropdown</span><span class="text-sm font-semibold text-ink">Alinhado à esquerda</span></div>
                <x-forms.dropdown id="kit-dropdown-start" label="Opções">
                    <x-forms.dropdown-item href="{{ route('customers.index') }}" icon="users">Ir para clientes</x-forms.dropdown-item>
                    <x-forms.dropdown-item :action="route('reference.kit.demo')" icon="eye-slash" :fields="['demo' => 1]">Ação AJAX (demonstração)</x-forms.dropdown-item>
                    <div role="separator" class="my-1.5 h-px bg-line"></div>
                    <x-forms.dropdown-item :action="route('reference.kit.demo')" icon="trash" :disabled="true">Indisponível</x-forms.dropdown-item>
                </x-forms.dropdown>
            </div>

            <div class="{{ $card }}">
                <div class="{{ $head }}"><span class="{{ $tag }}">x-forms.dropdown-item</span><span class="text-sm font-semibold text-ink">Alinhado à direita</span></div>
                <div class="flex justify-end">
                    <x-forms.dropdown id="kit-dropdown-end" label="Mais" align="end" width="w-48">
                        <x-forms.dropdown-item href="{{ route('calendar.index') }}" icon="calendar-days">Abrir agenda</x-forms.dropdown-item>
                        <x-forms.dropdown-item for="kit-dropdown-file" icon="arrow-up-tray">Escolher arquivo</x-forms.dropdown-item>
                    </x-forms.dropdown>
                    <input type="file" id="kit-dropdown-file" class="sr-only" tabindex="-1">
                </div>
            </div>
        </div>
    </section>

</x-layouts.layout>
