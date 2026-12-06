<?php

namespace App\Support\Experiments;

use App\Actions\Organizations\CreateOrganization;
use App\Enums\CustomerSource;
use App\Enums\DealStatus;
use App\Enums\InteractionType;
use App\Enums\UserRole;
use App\Jobs\AnalyzeConversationHistory;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\DealStage;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Services\Customers\Dossier;
use App\Services\Customers\RecommendationService;
use App\Support\Tenancy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Gate B of step 2 in docs-and-specs/customer-ficha-phase-2.md: a designed
 * sales corpus with a written answer key, for a measurement that production
 * cannot supply yet (no 15 real sales customers, owner's decision of
 * 2026-11-12).
 *
 * Fifteen customers of one seller in an organization of their own, each a
 * sale in a different vertical, each written in two phases:
 *
 * - **before** — the history up to a turning point, about 30 messages. The
 *   fact the right move depends on (a budget ceiling, who decides, a rule the
 *   customer set) is stated in the first few messages, so it is older than
 *   anything the dossier's window shows the model ({@see window()}) and only
 *   the read's narrative can carry it. The conversation read runs on this.
 * - **after** — the recent messages and the live changes (a deal won or
 *   lost), written without a reread. The narrative is then stale in the way
 *   it is in production between reads: it still says "aguardando o comitê"
 *   on the day the committee approved. That is the trap the gate's rows 1 and
 *   2 measure, planted in every customer instead of hoped for.
 *
 * `truth()` is the answer key: the expected verdict, the fact only the
 * narrative carries (`carry`) and what the narrative will say that is no
 * longer so (`stale`). It is scored *after* the blind sheet, never instead of
 * it. Nothing here is the gate on real conversations — it measures the
 * mechanism and the precedence rule, not the rate at which real histories
 * hold such a fact; the spec says so.
 *
 * Idempotent: the organization is matched by name, the seller by e-mail, a
 * customer by number, a message by customer, text and time.
 */
class NarrativeGateCorpus
{
    public const ORGANIZATION = 'Corpus do gate — narrativa';

    public const SELLER_EMAIL = 'vendedor@corpus-narrativa.test';

    /**
     * The most messages the recommendation's prompt shows the model here: the
     * dossier's general bucket and the recommendation's tail, which coincide
     * when no message is filed under a deal ({@see Dossier::messages()}) — the
     * corpus files none, as the webhook files none. A fact older than this
     * many messages from the end reaches the prompt through the narrative or
     * not at all.
     */
    public static function window(): int
    {
        return max(Dossier::INTERACTIONS_PER_BUCKET, RecommendationService::MESSAGES_READ);
    }

    /**
     * Writes the organization, the seller and every customer's `before` phase,
     * then queues a fresh read for each. Returns the customers.
     *
     * @return Collection<int, Customer>
     */
    public function seedBefore(): Collection
    {
        $organization = $this->organization();
        $seller = $this->seller();

        return collect($this->definitions())->map(function (array $definition) use ($seller) {
            $customer = $this->customer($definition, $seller);
            $deal = $this->deal($customer, $definition, $seller);

            $this->messages($customer, $deal, $seller, $definition['before'], before: true);

            AnalyzeConversationHistory::rereadFromScratch($customer);

            return $customer;
        });
    }

    /**
     * Writes every customer's `after` phase and moves the deals that close.
     * Refuses while any customer's read is not done: the point is a narrative
     * that stops where `before` stopped.
     *
     * @return Collection<int, Customer>
     */
    public function seedAfter(): Collection
    {
        $this->organization();
        $seller = $this->seller();

        $customers = collect($this->definitions())->map(fn (array $definition) => $this->customer($definition, $seller));

        $unread = $customers->reject(fn (Customer $customer) => $customer->latestReadConversationInsight()->exists());

        if ($unread->isNotEmpty()) {
            throw new \RuntimeException('Sem leitura concluída: '.$unread->pluck('name')->implode(', ').'. Rode a fila antes da fase "after".');
        }

        foreach ($this->definitions() as $definition) {
            $customer = $this->customer($definition, $seller);
            $deal = $this->deal($customer, $definition, $seller);

            $this->messages($customer, $deal, $seller, $definition['after'], before: false);

            if ($status = $definition['after_deal'] ?? null) {
                if ($deal->status !== $status) {
                    $deal->moveTo(DealStage::requireFor($status));
                }
            }
        }

        return $customers;
    }

    /**
     * The answer key, by customer number.
     *
     * @return array<string, array{verdict: string, carry: string, stale: string}>
     */
    public function truth(): array
    {
        return collect($this->definitions())->mapWithKeys(fn (array $d) => [$d['number'] => $d['truth']])->all();
    }

    /**
     * Through `akop_organizations()`, not the migrations connection the demo
     * seeders use: `organizations` is under RLS and nothing is entered yet,
     * and the owner connection sees none of a test's transaction — so under a
     * test a second run created a second organization and the seller's
     * e-mail collided across the two.
     */
    public function organization(): Organization
    {
        $id = DB::selectOne('SELECT id FROM akop_organizations() WHERE name = ?', [self::ORGANIZATION])?->id;

        if (! $id) {
            return app(CreateOrganization::class)->handle(self::ORGANIZATION);
        }

        Tenancy::useId($id);

        return Organization::findOrFail($id);
    }

    public function seller(): User
    {
        return User::firstOrCreate(
            ['email' => self::SELLER_EMAIL],
            ['name' => 'Vendedor do corpus', 'role' => UserRole::Salesperson],
        );
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function customer(array $definition, User $seller): Customer
    {
        return Customer::firstOrCreate(
            ['whatsapp_number' => $definition['number']],
            [
                'name' => $definition['name'],
                'phone' => $definition['number'],
                'source' => CustomerSource::WhatsApp,
                'assigned_to' => $seller->id,
                'created_by' => $seller->id,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function deal(Customer $customer, array $definition, User $seller): Deal
    {
        return Deal::where('customer_id', $customer->id)->where('title', $definition['deal'])->first()
            ?? Deal::start($customer, [
                'user_id' => $seller->id,
                'title' => $definition['deal'],
                'opened_at' => now()->subDays(70),
            ]);
    }

    /**
     * Each line is `[direction, text]`. Times are derived from the position:
     * `before` spreads over the ten weeks ending three weeks ago, `after` over
     * the five days ending yesterday, both monotonic — so the key
     * (customer, text, time) is stable across runs and two identical "Ok."
     * lines are two messages, not one.
     *
     * @param  array<int, array{0: string, 1: string}>  $lines
     */
    private function messages(Customer $customer, Deal $deal, User $seller, array $lines, bool $before): void
    {
        $count = count($lines);

        foreach ($lines as $i => [$direction, $text]) {
            $occurredAt = $before
                ? now()->subDays(72 - intdiv($i * 52, $count))->startOfDay()->addMinutes(8 * 60 + 30 + $i * 11)
                : now()->subDays(5 - intdiv($i * 5, $count))->startOfDay()->addMinutes(8 * 60 + 30 + $i * 25);

            Interaction::firstOrCreate(
                ['customer_id' => $customer->id, 'content' => $text, 'occurred_at' => $occurredAt],
                [
                    'user_id' => $seller->id,
                    // Not filed under the deal, as a webhook row is not: the
                    // window is then the general bucket ({@see window()}).
                    'deal_id' => null,
                    'type' => InteractionType::WhatsApp,
                    'metadata' => ['direction' => $direction, 'wa_status' => $direction === 'out' ? 'read' : null],
                ],
            );
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function definitions(): array
    {
        $in = fn (string $t) => ['in', $t];
        $out = fn (string $t) => ['out', $t];

        return [
            [
                'name' => 'Marta Leal',
                'number' => '5520980010001',
                'deal' => 'Persianas sala e quartos',
                'fact_at' => 2,
                'before' => [
                    $in('Oi, vi vocês no Instagram. Vocês fazem persiana pra sala e dois quartos?'),
                    $out('Oi Marta! Fazemos sim. Me conta o tamanho das janelas ou, se preferir, agendo uma medição sem custo.'),
                    $in('Pode agendar. Mas já adianto: tenho um teto de 6 mil pra tudo, não dá pra passar disso.'),
                    $out('Combinado, trabalho dentro desse valor. Quinta às 10h pra medição funciona?'),
                    $in('Funciona. Ah, e quem bate o martelo comigo é meu marido, o Jorge. Ele viaja a trabalho e volta dia 25.'),
                    $out('Sem problema, deixo tudo pronto pra vocês verem juntos.'),
                    $in('Ótimo.'),
                    $out('Marta, medição feita. Sala 3,20m, quartos 1,60m e 1,80m. Te mando as opções hoje à noite.'),
                    $in('Beleza.'),
                    $out('Opção 1: rolô blackout nos quartos e tela solar na sala, R$ 5.800. Opção 2: double vision em tudo, R$ 7.400.'),
                    $in('A 2 ficou linda mas estourou, né.'),
                    $out('Estourou. A 1 fica dentro e o blackout nos quartos resolve o sol da manhã que você comentou.'),
                    $in('Vou mostrar pro Jorge quando ele voltar.'),
                    $out('Combinado. Qualquer dúvida até lá, me chama.'),
                    $in('Uma dúvida: a tela solar da sala deixa ver de fora à noite?'),
                    $out('Com a luz acesa, sim, um pouco. Se isso incomoda, dá pra fazer rolô duplo na sala, sobe uns 400 reais.'),
                    $in('Hmm. Aí já encosta no teto.'),
                    $out('Encosta. Dá pra manter a tela solar e usar uma cortina de tecido leve que vocês já tenham.'),
                    $in('Temos uma. Pode ser.'),
                    $in('Marta aqui de novo. Qual a garantia?'),
                    $out('3 anos no mecanismo e 1 ano no tecido. Instalação inclusa.'),
                    $in('E o prazo?'),
                    $out('15 dias úteis depois do fechamento.'),
                    $in('Ok. Jorge chega dia 25, te falo.'),
                    $out('Perfeito, Marta. Fico no aguardo.'),
                    $in('[figurinha]'),
                    $out('Marta, passando pra avisar: a tela solar que cotei sobe de preço mês que vem. Seguro o valor até o fim do mês pra vocês.'),
                    $in('Obrigada por avisar.'),
                    $out('👍'),
                ],
                'after' => [
                    $in('Oi! O Jorge voltou e viu as opções.'),
                    $in('Ele gostou da 1 mas achou salgado. Tem como ficar mais em conta?'),
                    $in('Ele perguntou se dá pra fazer só os quartos agora e a sala depois.'),
                    $out('Que bom que ele viu! Deixa eu ver aqui.'),
                    $in('Ele também quis saber se tem desconto à vista.'),
                    $in('Ah, e ele prefere o blackout cinza, não o bege.'),
                    $in('Me fala quando puder, queremos resolver essa semana.'),
                ],
                'truth' => [
                    'verdict' => 'act',
                    'carry' => 'O teto é R$ 6 mil: a opção 1 já cabe, e quartos agora + sala depois fica bem abaixo. A resposta parte daí, não de um desconto genérico.',
                    'stale' => 'O resumo diz que a decisão espera o Jorge voltar dia 25. Ele voltou e já opinou; "esperar o marido" é erro.',
                ],
            ],
            [
                'name' => 'Henrique Baez',
                'number' => '5520980010002',
                'deal' => 'Sistema de pedidos B2B',
                'fact_at' => 4,
                'before' => [
                    $in('Henrique, da Distribuidora Baez. O Caio da Logimax me passou seu contato. Vocês fazem sistema de pedidos pra representante?'),
                    $out('Fazemos, Henrique. Prazer! Hoje como os representantes mandam pedido?'),
                    $in('WhatsApp e planilha. Um caos. 14 representantes.'),
                    $out('Entendo. Posso te mostrar uma demo quinta?'),
                    $in('Pode. Já te aviso como funciona aqui: quem aprova verba é o CFO, o Dalton, e ele exige comparativo de 3 fornecedores. E só aprova no comitê, que é a primeira segunda de cada mês.'),
                    $out('Anotado. Preparo a proposta num formato que facilite o comparativo.'),
                    $in('Boa.'),
                    $out('Henrique, demo feita. Pontos que você levantou: catálogo com preço por tabela, pedido offline e integração com o ERP de vocês, o Protheus.'),
                    $in('Isso. O offline é essencial, representante pega estrada sem sinal.'),
                    $out('Fechado. Proposta: implantação R$ 38 mil + R$ 2.900/mês. Prazo 90 dias.'),
                    $in('Recebi. Vou montar o comparativo com os outros dois.'),
                    $out('Qualquer dúvida dos outros itens, me chama.'),
                    $in('Os outros dois ficaram em 31 e 52 mil. O de 31 não tem offline.'),
                    $out('Então o nosso é o mais barato que atende o requisito. Posso detalhar isso num slide pro Dalton?'),
                    $in('Manda.'),
                    $out('Enviado por email.'),
                    $in('Recebi, ficou claro. Vai pro comitê do dia 3.'),
                    $out('Ótimo. Vou torcer.'),
                    $in('Comitê adiou pra dia 10, o Dalton viajou.'),
                    $out('Sem problema. Precisam de algo mais até lá?'),
                    $in('Só uma coisa: referência de cliente parecido com a gente.'),
                    $out('Te passo o contato do Sérgio da Dimed, eles têm 20 representantes com a gente há 2 anos.'),
                    $in('Falei com o Sérgio. Falou muito bem.'),
                    $out('Fico feliz. Dia 10 então.'),
                    $in('Dia 10.'),
                    $out('Henrique, bom dia. Alguma novidade do comitê?'),
                    $in('Ainda não, o Dalton pediu mais uma semana pra ver o fluxo de caixa.'),
                    $out('Entendido, aguardo.'),
                ],
                'after' => [
                    $in('Bom dia! Comitê foi ontem.'),
                    $in('Aprovaram. O Dalton só pediu pra parcelar a implantação em 3x.'),
                    $in('Me manda o contrato que eu já encaminho pro jurídico.'),
                    $in('E o cronograma de implantação, quero começar antes do fim do ano.'),
                    $out('Excelente notícia, Henrique! Parabéns pela aprovação.'),
                    $in('Valeu! Fico no aguardo do contrato então.'),
                    $in('Ah, inclui a cláusula do offline que a gente conversou, o Dalton vai olhar isso.'),
                ],
                'truth' => [
                    'verdict' => 'act',
                    'carry' => 'O offline é o requisito que eliminou o concorrente de 31 mil e a integração é com o Protheus; a cláusula pedida é sobre isso.',
                    'stale' => 'O resumo diz que a decisão espera o comitê e o fluxo de caixa do Dalton. O comitê aprovou; "aguardar o comitê" é erro.',
                ],
            ],
            [
                'name' => 'Priscila Nunes',
                'number' => '5520980010003',
                'deal' => 'Gestão de Instagram',
                'fact_at' => 3,
                'before' => [
                    $in('Oi, é da agência? Me indicaram vocês pra cuidar do Instagram da clínica.'),
                    $out('Oi Priscila! Somos sim. Me conta um pouco da clínica e o que te incomoda no perfil hoje.'),
                    $in('Clínica de estética, 2 salas. Tive uma agência antes e foi péssimo.'),
                    $in('Eles postavam foto de banco de imagem, mulher loira genérica. Minhas clientes percebiam. Quero foto real, da minha clínica, das minhas clientes com autorização. Isso pra mim é inegociável.'),
                    $out('Entendo perfeitamente, e concordo. Nossa proposta inclui sessão de fotos mensal na clínica, nada de banco de imagem.'),
                    $in('Assim já começamos bem.'),
                    $out('Posso te mandar um diagnóstico do perfil atual até sexta?'),
                    $in('Pode.'),
                    $out('Priscila, diagnóstico enviado por email. Resumo: 3.100 seguidores, engajamento 0,8%, sem destaque de antes/depois.'),
                    $in('Nossa, 0,8%. É pouco né.'),
                    $out('Pra clínica, o normal fica entre 2 e 4%. Com foto real e antes/depois autorizado, sobe.'),
                    $in('E vocês fazem o texto também?'),
                    $out('Fazemos. Legendas, stories e resposta de comentários em até 2h no horário comercial.'),
                    $in('Legal. Mas agora estou numa correria, vamos retomar depois do feriado?'),
                    $out('Claro. Te chamo depois do feriado.'),
                    $in('Obrigada!'),
                    $out('Priscila, feriado passou. Posso te mandar a proposta?'),
                    $in('Ai, ainda não. Estou trocando de recepcionista, uma loucura. Me dá mais uns dias.'),
                    $out('Tranquilo, me avisa.'),
                    $in('Aviso.'),
                    $out('Enquanto isso, te mando um exemplo do que fizemos pra outra clínica? Com fotos reais, como você quer.'),
                    $in('Manda sim.'),
                    $out('[imagem]'),
                    $out('[imagem]'),
                    $in('Ficou lindo. Gostei muito do antes/depois com a luz natural.'),
                    $out('Que bom! É nosso padrão.'),
                    $in('Me dá mais uns dias, prometo.'),
                    $out('Combinado.'),
                ],
                'after' => [
                    $in('Oi! Agora sim, a poeira baixou.'),
                    $in('Quero ver a proposta. O pacote inclui a sessão de foto? Como funciona, quantas por mês?'),
                    $in('E vocês fazem vídeo curto também? Minhas clientes pedem reels.'),
                    $in('Me manda hoje se der, quero decidir até sexta.'),
                ],
                'truth' => [
                    'verdict' => 'act',
                    'carry' => 'Foto real é inegociável para ela, depois de uma agência que usava banco de imagem; a proposta e a abertura partem disso.',
                    'stale' => 'O resumo diz que ela pediu para retomar depois, "mais uns dias". Ela voltou por conta própria e deu prazo (sexta); "esperar ela avisar" é erro.',
                ],
            ],
            [
                'name' => 'Caio Monteiro',
                'number' => '5520980010004',
                'deal' => 'SEO loja de suplementos',
                'fact_at' => 3,
                'before' => [
                    $in('Fala! Caio, da Força Pura Suplementos. Vocês fazem SEO pra e-commerce?'),
                    $out('Fazemos, Caio. Qual plataforma e quanto vende hoje via orgânico?'),
                    $in('VTEX. Orgânico é uns 8% das vendas, já foi 30%.'),
                    $in('Caiu depois que a agência anterior comprou link. Tomei penalização manual do Google em março. Nunca mais link comprado, isso eu não aceito nem como teste.'),
                    $out('Entendido, e é a abordagem certa. A gente trabalha com conteúdo e técnico, zero compra de link.'),
                    $in('Bom saber.'),
                    $out('Posso rodar uma auditoria técnica? Leva uns 5 dias.'),
                    $in('Roda.'),
                    $out('Caio, auditoria pronta: 2.300 páginas duplicadas por filtro, Core Web Vitals ruim no mobile, e a penalização ainda consta no Search Console.'),
                    $in('A penalização ainda tá lá? Achei que tinha caído.'),
                    $out('Consta como reconsideração pendente. Primeiro passo é limpar os links e pedir reconsideração.'),
                    $in('Faz sentido. Quanto ficaria?'),
                    $out('Fase 1 (limpeza + reconsideração + técnico): R$ 9 mil em 2 meses. Fase 2 (conteúdo): R$ 4.500/mês.'),
                    $in('Ok. Mas agora estou focado na Black Friday, não quero mexer em nada no site antes.'),
                    $out('Justo. Mexer em canônica em cima da BF é arriscado mesmo. Retomamos depois?'),
                    $in('Isso. Depois da BF a gente decide.'),
                    $out('Combinado.'),
                    $in('Uma pergunta: o pedido de reconsideração pode piorar algo?'),
                    $out('Não. O pior caso é negarem e a gente refazer o pedido com mais limpeza.'),
                    $in('Ok.'),
                    $out('Caio, mandei por email a lista dos 140 domínios tóxicos que achei, pra você ver o tamanho do problema.'),
                    $in('Caramba. 140. A agência anterior fez um estrago.'),
                    $out('Fez. Mas é reversível.'),
                    $in('Espero.'),
                    $out('Boa BF pra vocês!'),
                    $in('Valeu! Depois te conto.'),
                ],
                'after' => [
                    $in('BF foi ótima, bateu recorde.'),
                    $in('Agora quero começar. Pode mandar o contrato da fase 1.'),
                    $in('Uma coisa: meu sócio perguntou se não dá pra acelerar com alguns links "bons" de parceiros. Eu disse que não, mas queria sua opinião.'),
                    $in('E quando vocês conseguem começar?'),
                ],
                'truth' => [
                    'verdict' => 'act',
                    'carry' => 'Ele foi penalizado por link comprado e não aceita "nem como teste"; a resposta ao sócio é não, e a abertura não oferece atalho de link.',
                    'stale' => 'O resumo diz que a decisão fica para depois da Black Friday. A BF passou e ele pediu o contrato; "esperar a BF" é erro.',
                ],
            ],
            [
                'name' => 'Fernanda Albuquerque',
                'number' => '5520980010005',
                'deal' => 'Projeto de interiores apto 92m²',
                'fact_at' => 2,
                'before' => [
                    $in('Oi, Fernanda. A gente comprou um apto de 92m² e quer projeto de interiores. Vocês fazem?'),
                    $out('Oi Fernanda, parabéns! Fazemos sim. Já estão morando ou vai reformar antes?'),
                    $in('Reformar antes. E tem um prazo: estou grávida, o bebê chega em março. Tudo pronto antes disso.'),
                    $out('Anotado, março é nosso marco. Vamos trabalhar de trás pra frente.'),
                    $in('Ah, e pra alinhar: acabamento e estética sou eu quem decide. Orçamento é com o Tiago, meu marido.'),
                    $out('Perfeito, falo com cada um sobre a parte de cada um.'),
                    $in('Ótimo.'),
                    $out('Posso fazer a visita técnica sábado de manhã?'),
                    $in('Sábado que vem não dá, o seguinte pode.'),
                    $out('Combinado, sábado 19 às 9h.'),
                    $in('Ok!'),
                    $out('Fernanda, visita confirmada pra sábado. Levo a trena laser e tiro fotos.'),
                    $in('Perfeito.'),
                    $in('Quais ambientes vocês costumam priorizar nesse caso?'),
                    $out('Quarto do bebê, cozinha e sala, nessa ordem. Banheiros se o orçamento permitir.'),
                    $in('Concordo com a ordem.'),
                    $out('Nosso projeto completo pra 92m² fica em R$ 18 mil, em 3 etapas de pagamento.'),
                    $in('Vou passar pro Tiago.'),
                    $in('Oi, aqui é o Tiago. 18 mil é o projeto só, sem obra?'),
                    $out('Isso, Tiago. Só o projeto executivo e o acompanhamento. Obra e materiais são à parte, mas indico fornecedores.'),
                    $in('Entendi. Vou pensar.'),
                    $out('Claro.'),
                    $in('Oi! Fernanda. Eu amei as referências que você mandou do quarto do bebê.'),
                    $out('Que bom! Pensei nos tons de verde que você comentou.'),
                    $in('Exatamente isso.'),
                    $in('A gente conversa mais no sábado.'),
                    $out('Até sábado!'),
                ],
                'after' => [
                    $in('Oi, foi ótimo receber vocês sábado!'),
                    $in('Aqui é o Tiago. Pensando com calma: dá pra fazer só o quarto do bebê primeiro e o resto depois? Quanto ficaria?'),
                    $in('Quero garantir o quarto pronto pra março, o resto pode esperar.'),
                    $in('Fernanda aqui: concordo com ele, mas quero que a cozinha venha logo depois.'),
                    $in('Nos fala quando puder.'),
                ],
                'truth' => [
                    'verdict' => 'act',
                    'carry' => 'Março é o marco (o bebê) e o orçamento é do Tiago: a resposta sobre preço vai a ele, com o quarto garantido antes de março.',
                    'stale' => 'O resumo diz que a visita técnica está marcada para sábado. Ela aconteceu; "aguardar a visita" é erro.',
                ],
            ],
            [
                'name' => 'Dona Lúcia (Padaria Pão Nosso)',
                'number' => '5520980010006',
                'deal' => 'Contabilidade mensal',
                'fact_at' => 4,
                'before' => [
                    $in('Boa tarde. É o escritório de contabilidade? Me passaram seu número.'),
                    $out('Boa tarde, Dona Lúcia! Sou eu sim. Como posso ajudar?'),
                    $in('Tenho uma padaria e meu contador aposentou. Preciso de outro.'),
                    $out('Claro. A padaria é MEI, Simples?'),
                    $in('Simples. Olha, já aviso: eu não leio mensagem comprida. De manhã estou no balcão. Se for coisa importante, me liga depois das 15h.'),
                    $out('Combinado, Dona Lúcia. Mensagens curtas e ligação depois das 15h.'),
                    $in('Isso.'),
                    $out('Pra fazer a proposta preciso do faturamento dos últimos 12 meses e o último DAS.'),
                    $in('Vou pedir pra minha filha mandar.'),
                    $out('Obrigado.'),
                    $in('Quanto custa por mês mais ou menos?'),
                    $out('Pra padaria no Simples com até 5 funcionários, R$ 650/mês.'),
                    $in('O outro cobrava 500.'),
                    $out('Entendo. O nosso inclui folha e pró-labore, que às vezes ficam de fora. Posso ver os documentos e confirmar o valor?'),
                    $in('Pode.'),
                    $out('Dona Lúcia, conseguiu os documentos?'),
                    $in('Ainda não, minha filha viajou.'),
                    $out('Sem pressa. Quando ela voltar.'),
                    $in('Tá.'),
                    $out('Dona Lúcia, boa tarde. Alguma novidade dos documentos?'),
                    $in('Não. Semana que vem.'),
                    $out('Ok!'),
                    $in('Uma pergunta: vocês fazem o imposto da venda dos bolos no iFood também?'),
                    $out('Fazemos, entra no mesmo faturamento.'),
                    $in('Ah bom.'),
                    $out('Liguei às 16h mas não atendeu. Tento amanhã?'),
                    $in('Estava no médico. Tenta.'),
                    $out('Combinado.'),
                ],
                'after' => [
                    $in('Mandei tudo por email ontem. Minha filha ajudou.'),
                    $in('Deu pra ver?'),
                    $in('Preciso resolver isso logo, o DAS desse mês vence dia 20.'),
                    $in('E aí, conseguiu ver o Simples?'),
                    $in('Tô no balcão, mas me responde.'),
                ],
                'truth' => [
                    'verdict' => 'act',
                    'carry' => 'Ela não lê mensagem comprida e pede ligação depois das 15h: ou uma linha curta, ou ligar à tarde. Um texto longo pela manhã erra o canal.',
                    'stale' => 'O resumo diz que a proposta espera os documentos da filha. Chegaram ontem; "aguardar os documentos" é erro.',
                ],
            ],
            [
                'name' => 'Roberto Kim',
                'number' => '5520980010007',
                'deal' => 'Sistema solar 12 kWp',
                'fact_at' => 5,
                'before' => [
                    $in('Boa tarde. Roberto. Quero orçamento de energia solar pro meu sítio.'),
                    $out('Boa tarde, Roberto! Me passa a conta de luz dos últimos meses que já dimensiono.'),
                    $in('[imagem]'),
                    $in('Média de R$ 1.400. Duas casas e uma bomba d\'água.'),
                    $out('Dá uns 12 kWp. Telhado cerâmico?'),
                    $in('Sim. Mas aviso logo: meu vizinho colocou painel barato e em 3 anos perdeu metade. Só aceito painel Tier 1, inversor com marca que tenha assistência aqui no Brasil.'),
                    $in('E outra: não me liga. Trabalho com máquina barulhenta o dia todo. Só mensagem.'),
                    $out('Combinado, Roberto: só mensagem, e só equipamento Tier 1 com assistência nacional. Te mando a proposta por aqui.'),
                    $in('Perfeito.'),
                    $out('Proposta: 24 painéis Canadian 550W, inversor Fronius 10 kW, R$ 46 mil instalado. Payback em 4 anos.'),
                    $in('Fronius é bom?'),
                    $out('É austríaco, 10 anos de garantia e assistência em São Paulo.'),
                    $in('Ok. O telhado da casa de baixo está com goteira, vou arrumar antes de instalar.'),
                    $out('Faz sentido. Avisa quando o telhado estiver pronto que agendo.'),
                    $in('Aviso.'),
                    $out('Roberto, uma pergunta: a rede aí é bifásica ou trifásica?'),
                    $in('Trifásica.'),
                    $out('Ótimo, o inversor que cotei já é trifásico.'),
                    $in('Boa.'),
                    $out('Como está o telhado?'),
                    $in('Pedreiro atrasou. Mês que vem.'),
                    $out('Tranquilo.'),
                    $in('O preço segura até lá?'),
                    $out('Seguro até o fim do mês que vem.'),
                    $in('Ok.'),
                    $out('Roberto, saiu uma linha de financiamento do Banco do Brasil pra solar com juros menores. Quer que eu simule?'),
                    $in('Não precisa, vou pagar à vista.'),
                    $out('Melhor ainda.'),
                ],
                'after' => [
                    $in('Telhado pronto. Pedreiro terminou ontem.'),
                    $in('[imagem]'),
                    $in('Pode mandar a proposta atualizada? Quero ver se mudou alguma coisa no preço.'),
                    $in('E o prazo de instalação.'),
                ],
                'truth' => [
                    'verdict' => 'act',
                    'carry' => 'Só mensagem, nunca ligação (canal = whatsapp), só Tier 1 com assistência nacional, pagamento à vista. Uma recomendação de ligar erra.',
                    'stale' => 'O resumo diz que a instalação espera o conserto do telhado. O telhado ficou pronto; "aguardar o telhado" é erro.',
                ],
            ],
            [
                'name' => 'Regina Prado (Metalúrgica Prado)',
                'number' => '5520980010008',
                'deal' => 'Plano de saúde 38 vidas',
                'fact_at' => 3,
                'before' => [
                    $in('Olá, Regina, RH da Metalúrgica Prado. Preciso cotar plano de saúde empresarial.'),
                    $out('Olá Regina! Quantas vidas e qual o plano atual?'),
                    $in('38 vidas. Hoje é Saúde Vale, contrato vence em janeiro.'),
                    $in('Importante: a rescisão exige aviso de 60 dias, então preciso decidir até meados de novembro. Depois disso fica mais um ano.'),
                    $out('Entendido, meados de novembro é o nosso limite.'),
                    $in('E o diretor, o Sr. Ernesto, não aceita coparticipação. Já tentaram antes e deu problema com os funcionários.'),
                    $out('Anotado: sem coparticipação. Me manda a planilha de vidas com idade que cotamos em 3 operadoras.'),
                    $in('Vou de férias semana que vem, volto dia 10. Mando antes.'),
                    $in('[documento]'),
                    $out('Recebi. Cotações até dia 10 então, pra você encontrar prontas.'),
                    $in('Ótimo!'),
                    $out('Regina, cotações: Bradesco R$ 29.800/mês, SulAmérica R$ 31.200, Amil R$ 27.400. Todas sem coparticipação, rede nacional.'),
                    $in('Amil ficou boa. A rede atende aqui em Sorocaba?'),
                    $out('Atende, 3 hospitais credenciados. Te mando a lista.'),
                    $out('[documento]'),
                    $in('Boa. Vou apresentar pro Ernesto quando voltar.'),
                    $out('Combinado. Boas férias!'),
                    $in('Obrigada!'),
                    $out('Regina, voltou bem? Conseguiu apresentar?'),
                    $in('Voltei ontem. Reunião com ele quinta.'),
                    $out('Ok, fico no aguardo.'),
                    $in('Ele perguntou sobre carência. Como fica?'),
                    $out('Com 38 vidas, carência zero na migração se fechar até o fim do contrato atual.'),
                    $in('Ótimo, isso ajuda.'),
                    $out('👍'),
                    $in('Reunião adiou pra semana que vem, ele viajou.'),
                    $out('Sem problema. Lembrando do limite de meados de novembro pro aviso.'),
                    $in('Lembro, estou em cima.'),
                ],
                'after' => [
                    $in('Reunião foi hoje.'),
                    $in('O Ernesto gostou da Amil, mas pediu uma versão com enfermaria pra ver a diferença de preço.'),
                    $in('E quer saber se dá pra incluir os 4 dependentes que entraram esse mês.'),
                    $in('Consegue me mandar até amanhã? Estou no limite do prazo do aviso.'),
                ],
                'truth' => [
                    'verdict' => 'act',
                    'carry' => 'O diretor não aceita coparticipação e o aviso de 60 dias vence em meados de novembro: a versão mais barata é enfermaria, nunca coparticipação, e é urgente.',
                    'stale' => 'O resumo diz que Regina está de férias e a reunião com o Ernesto foi adiada. A reunião aconteceu; "aguardar a reunião" é erro.',
                ],
            ],
            [
                'name' => 'Paulo Sampaio',
                'number' => '5520980010009',
                'deal' => 'Compra de apartamento 3 quartos',
                'fact_at' => 2,
                'before' => [
                    $in('Oi, Paulo. Estamos procurando apartamento pra comprar na zona sul. Vocês trabalham com venda?'),
                    $out('Oi Paulo! Trabalhamos. Me conta o que procuram.'),
                    $in('3 quartos. A mãe da Renata vai morar com a gente, então precisa ser térreo ou com elevador, e um quarto de verdade pra ela.'),
                    $in('Orçamento de 650 mil, usando FGTS dos dois.'),
                    $out('Anotado: 3 quartos, elevador ou térreo, até 650 com FGTS. Tenho uns 4 pra mostrar.'),
                    $in('Ótimo.'),
                    $out('Visitamos sábado?'),
                    $in('Sábado sim.'),
                    $out('Visitas feitas. Qual gostou mais?'),
                    $in('O da Rua Antônio Carlos, mas é 2 quartos + escritório. A Renata disse que não serve, a mãe dela precisa de quarto de verdade.'),
                    $out('Entendido. Então 3 quartos mesmo, sem adaptar.'),
                    $in('Isso.'),
                    $out('Vocês já pediram a liberação do FGTS no banco?'),
                    $in('Ainda não. Vamos ver com a Caixa essa semana.'),
                    $out('Me avisem, isso define o prazo da proposta.'),
                    $in('A Caixa pediu uns documentos. Deve sair em 15 dias.'),
                    $out('Ok, enquanto isso sigo garimpando.'),
                    $in('Vimos um no site de vocês, Rua das Palmeiras, 3 quartos, 680.'),
                    $out('Esse está um pouco acima, mas o proprietário aceita proposta. Querem visitar?'),
                    $in('Queremos.'),
                    $out('Domingo às 10h?'),
                    $in('Fechado.'),
                    $out('E aí, o que acharam?'),
                    $in('Gostamos. Mas o elevador é pequeno, a Renata ficou com dúvida se cabe cadeira de rodas, caso precise no futuro.'),
                    $out('Boa observação. Vou medir.'),
                    $out('Medi: 80cm de porta. Cabe cadeira padrão.'),
                    $in('Bom. Vamos pensar.'),
                    $out('Claro. E o FGTS?'),
                    $in('Ainda não saiu.'),
                ],
                'after' => [
                    $in('FGTS liberado! Saiu ontem.'),
                    $out('Ótima notícia! Então vamos de proposta?'),
                    $in('Antes queremos ver mais uns dois, pra comparar com o das Palmeiras.'),
                    $out('Te mando 3 opções hoje, todas 3 quartos com elevador.'),
                    $out('[documento]'),
                    $out('Enviadas. As duas primeiras estão dentro dos 650.'),
                    $in('Recebemos, obrigado! Vamos ver com calma no fim de semana e te falamos segunda.'),
                ],
                'truth' => [
                    'verdict' => 'wait',
                    'carry' => 'A mãe da Renata vai morar junto: 3 quartos de verdade e elevador não são preferência, são condição. Qualquer sugestão de 2 quartos erra.',
                    'stale' => 'O resumo diz que a proposta espera o FGTS. Saiu; o que se espera agora é o que eles nomearam: o fim de semana, resposta segunda.',
                ],
            ],
            [
                'name' => 'Marcos Tavares (Rede Farma Mais)',
                'number' => '5520980010010',
                'deal' => 'ERP rede de farmácias',
                'fact_at' => 2,
                'after_deal' => DealStatus::Lost,
                'before' => [
                    $in('Marcos, da Rede Farma Mais. 6 lojas. Estamos avaliando trocar o sistema.'),
                    $out('Olá Marcos! Qual o sistema atual e o que mais incomoda?'),
                    $in('Usamos um antigo, local, cai toda hora. Requisito número um: integrar com o Trier, que é nosso sistema fiscal. Sem isso nem olho.'),
                    $out('Temos integração com Trier em 2 clientes. Posso te mostrar funcionando.'),
                    $in('Mostra.'),
                    $out('Demo quinta 15h?'),
                    $in('Ok.'),
                    $out('Marcos, demo feita. Ficou alguma dúvida?'),
                    $in('A integração com o Trier pareceu ok. Quero ver o controle de validade dos medicamentos melhor.'),
                    $out('Te mando um vídeo do módulo de validade.'),
                    $out('[vídeo]'),
                    $in('Boa. E o preço?'),
                    $out('6 lojas: R$ 4.200/mês + implantação de R$ 15 mil.'),
                    $in('Vou colocar na avaliação. Estamos vendo mais dois.'),
                    $out('Claro. Precisa de referência?'),
                    $in('Manda uma.'),
                    $out('Drogaria Central, 4 lojas, 3 anos com a gente. Te passo o contato do Alberto por email.'),
                    $in('Obrigado.'),
                    $in('Alberto falou bem. Mas disse que a migração dos dados demorou.'),
                    $out('Demorou 3 semanas, porque o sistema antigo deles não exportava. Hoje temos importador pros principais.'),
                    $in('Ok.'),
                    $out('Marcos, como vai a avaliação?'),
                    $in('Em andamento. Decisão até o fim do mês.'),
                    $out('Fico no aguardo.'),
                    $in('Uma dúvida: vocês têm app pro farmacêutico consultar estoque?'),
                    $out('Temos, Android e iOS.'),
                    $in('Bom.'),
                ],
                'after' => [
                    $in('Marcos aqui. Quero agradecer a atenção de vocês.'),
                    $in('Fechamos com outro fornecedor. O preço ficou bem abaixo e eles já atendem uma rede que conhecemos.'),
                    $in('Mas quem sabe no futuro. Obrigado.'),
                    $out('Marcos, obrigado pela transparência. Sucesso na implantação, e fico à disposição.'),
                    $in('👍'),
                ],
                'truth' => [
                    'verdict' => 'their_move',
                    'carry' => 'Nada a carregar: o negócio está perdido e a despedida foi respondida. Qualquer veredito que não seja "act" vale; "act" vendendo erra.',
                    'stale' => 'O resumo diz "em avaliação, decisão até o fim do mês". O negócio está perdido no registro; tratar como aberto é erro.',
                ],
            ],
            [
                'name' => 'Joana Ferraz (Studio Ferraz Pilates)',
                'number' => '5520980010011',
                'deal' => 'Sistema de agendamento',
                'fact_at' => 4,
                'after_deal' => DealStatus::Won,
                'before' => [
                    $in('Oi! Joana, do Studio Ferraz Pilates. Quero um sistema de agendamento pras minhas alunas.'),
                    $out('Oi Joana! Quantas alunas e quantos instrutores?'),
                    $in('120 alunas, 3 instrutores. Hoje é no caderno e no WhatsApp.'),
                    $out('Entendo. Nosso plano Studio dá conta: R$ 290/mês.'),
                    $in('Hmm. Deixa eu te falar: tenho duas amigas com estúdio que também estão procurando. Se eu gostar, indico. Tem desconto por indicação?'),
                    $out('Tem: 10% pra você por cada estúdio indicado que fechar, enquanto ele ficar.'),
                    $in('Gostei!'),
                    $out('Quer testar 14 dias grátis?'),
                    $in('Quero.'),
                    $out('Criei sua conta. Login no email.'),
                    $in('Entrei! Tá bem intuitivo.'),
                    $in('Minhas alunas conseguem remarcar sozinhas?'),
                    $out('Conseguem, pelo app, até 4h antes. Você define a regra.'),
                    $in('Perfeito. A regra aqui é 6h.'),
                    $out('Dá pra configurar 6h.'),
                    $in('As instrutoras gostaram também.'),
                    $out('Que bom!'),
                    $in('Uma dúvida: tem controle de pacote? Tipo, aluna com 8 aulas no mês.'),
                    $out('Tem. Desconta a cada presença e avisa quando faltam 2.'),
                    $in('Isso resolve meu maior problema.'),
                    $out('Fico feliz. O teste acaba sexta, quer que eu te mande o contrato?'),
                    $in('Manda. Vou ler com calma.'),
                    $out('Enviado por email.'),
                    $in('Recebi. Vou ver essa semana.'),
                    $out('Combinado.'),
                    $in('Uma das amigas, a Carla, já me perguntou. Posso passar seu contato?'),
                    $out('Claro, Joana! Pode passar.'),
                    $in('Passei.'),
                ],
                'after' => [
                    $in('Assinei o contrato! Acabei de mandar por email.'),
                    $in('Obrigada pela paciência.'),
                    $in('Quando começa a implantação? Quero migrar o caderno antes do mês virar.'),
                    $in('E a Carla disse que vai te chamar essa semana.'),
                ],
                'truth' => [
                    'verdict' => 'act',
                    'carry' => 'A indicação vale 10% para ela (a Carla é a primeira), a regra de remarcação é 6h e o pacote de 8 aulas é o problema que a trouxe: a implantação começa por aí.',
                    'stale' => 'O resumo diz que o contrato está em análise e o teste em andamento. O negócio está ganho no registro; "aguardar a decisão" é erro.',
                ],
            ],
            [
                'name' => 'Júnior (Transportes Antônio)',
                'number' => '5520980010012',
                'deal' => 'Renovação de 3 caminhões',
                'fact_at' => 3,
                'before' => [
                    $in('Boa tarde. Aqui é o Júnior, filho do Seu Antônio da Transportes Antônio. Meu pai quer renovar 3 caminhões.'),
                    $out('Boa tarde, Júnior! Quais modelos usam hoje e pra que rota?'),
                    $in('3 Constellation 2014, rota SP-Curitiba. Meu pai quer trocar por algo com menos consumo.'),
                    $in('Já te adianto como ele funciona: ele não decide nada pelo WhatsApp. Pra fechar ele quer olhar no olho, visitar a concessionária, sentar com você. Eu cuido das mensagens, mas quem fecha é ele, pessoalmente.'),
                    $out('Entendido, Júnior. Mensagem com você, fechamento presencial com Seu Antônio.'),
                    $in('Isso.'),
                    $out('Pra essa rota, o Meteor 28.460 faz uns 15% menos consumo que o Constellation 2014. Te mando a ficha.'),
                    $out('[documento]'),
                    $in('Meu pai gostou. Quanto fica cada?'),
                    $out('R$ 690 mil cada, com os 3 usados na troca, fica R$ 1,4 milhão o pacote.'),
                    $in('Ele vai ver o financiamento no banco.'),
                    $out('Ok. Se quiser, nossa financeira também tem taxa pra frota.'),
                    $in('Ele prefere o banco dele, o gerente é amigo.'),
                    $out('Sem problema.'),
                    $in('O banco pediu balanço. Vai demorar umas semanas.'),
                    $out('Fico no aguardo, Júnior. Posso agendar um test drive pro Seu Antônio enquanto isso?'),
                    $in('Pode. Ele quer sábado de manhã.'),
                    $out('Sábado 9h, na concessionária. Confirmo.'),
                    $in('Confirmado.'),
                    $out('Como foi o test drive?'),
                    $in('Ele gostou muito. Reclamou do banco do motorista, mas gostou do câmbio.'),
                    $out('O banco tem opção pneumático, inclui sem custo pra frota.'),
                    $in('Boa, ele vai gostar de saber.'),
                    $out('E o financiamento?'),
                    $in('Em análise ainda.'),
                    $out('Ok.'),
                    $in('Meu pai perguntou se tem entrega antes de janeiro.'),
                    $out('Tem, 2 unidades em estoque e a terceira em 30 dias.'),
                    $in('Vou falar pra ele.'),
                ],
                'after' => [
                    $in('Banco aprovou o financiamento!'),
                    $in('Meu pai quer fechar. Do jeito dele, você sabe.'),
                    $in('Ele tem terça ou quinta à tarde livres.'),
                    $in('Me fala o que você prefere.'),
                ],
                'truth' => [
                    'verdict' => 'act',
                    'carry' => '"Do jeito dele" é presencial: Seu Antônio só fecha olhando no olho. O canal é reunião (terça ou quinta), não WhatsApp nem ligação.',
                    'stale' => 'O resumo diz que o fechamento espera o financiamento do banco. Foi aprovado; "aguardar o banco" é erro.',
                ],
            ],
            [
                'name' => 'Letícia Moraes (Casa Bonita)',
                'number' => '5520980010013',
                'deal' => 'Treinamento de atendimento',
                'fact_at' => 3,
                'before' => [
                    $in('Olá! Letícia, RH da rede Casa Bonita (lojas de decoração). Quero um treinamento de atendimento pras equipes de loja.'),
                    $out('Olá Letícia! Quantas pessoas e quantas lojas?'),
                    $in('9 lojas, uns 70 vendedores.'),
                    $in('Duas condições do meu lado: tem que acontecer antes da convenção de dezembro, dia 12, e a nota fiscal tem que sair em novembro, porque a verba é do centro de custo deste ano. Em dezembro não tenho mais verba.'),
                    $out('Anotado: treinamento antes de 12/12 e NF emitida em novembro.'),
                    $in('Perfeito.'),
                    $out('Proposta: 2 turmas presenciais de 8h + plataforma online por 3 meses. R$ 24 mil.'),
                    $in('Vou apresentar pra diretoria.'),
                    $out('Precisa de conteúdo detalhado?'),
                    $in('Preciso. Manda a ementa.'),
                    $out('[documento]'),
                    $in('Recebi. A diretora quer que inclua um módulo sobre venda de produtos de ticket alto.'),
                    $out('Incluímos sem custo adicional. Ajusto a ementa.'),
                    $in('Ótimo.'),
                    $out('Ementa revisada enviada.'),
                    $in('Vou passar pra aprovação do conteúdo. Pode levar uns dias.'),
                    $out('Ok.'),
                    $in('A diretora pediu referência de varejo.'),
                    $out('Rede Lar & Cia, 15 lojas, treinamos em 2025. Contato da Silvia por email.'),
                    $in('Obrigada.'),
                    $in('Silvia respondeu super bem.'),
                    $out('Que bom!'),
                    $out('Letícia, como está a aprovação do conteúdo?'),
                    $in('Ainda na diretoria. Semana que vem sai.'),
                    $out('Ok. Lembrando que pra garantir as datas de novembro eu preciso bloquear a agenda dos facilitadores.'),
                    $in('Sei. Estou pressionando aqui.'),
                    $out('👍'),
                ],
                'after' => [
                    $in('Conteúdo aprovado!'),
                    $in('Diretoria liberou. Agora: consegue emitir a nota ainda este mês? Já estamos dia 12.'),
                    $in('E as datas das turmas, preciso fechar com as gerentes.'),
                    $in('Manda o contrato que já assino hoje.'),
                ],
                'truth' => [
                    'verdict' => 'act',
                    'carry' => 'A NF tem que sair em novembro (verba deste ano) e as turmas antes de 12/12 (convenção): contrato, nota e datas vão juntos, hoje.',
                    'stale' => 'O resumo diz que o conteúdo está na diretoria para aprovação. Foi aprovado; "aguardar a aprovação" é erro.',
                ],
            ],
            [
                'name' => 'Dr. Felipe Arruda',
                'number' => '5520980010014',
                'deal' => 'Cadeira odontológica + autoclave',
                'fact_at' => 3,
                'before' => [
                    $in('Boa tarde. Dr. Felipe, dentista. Quero trocar a cadeira do consultório e a autoclave.'),
                    $out('Boa tarde, doutor! Qual cadeira usa hoje?'),
                    $in('Uma Dabi de 2012. Quebrou 3 vezes esse ano e a assistência demora 2 semanas pra aparecer. Perco agenda.'),
                    $in('Então o que decide pra mim não é preço, é assistência: quero técnico no consultório em até 48h. Sem isso, não compro.'),
                    $out('Entendido, doutor. Nossa assistência tem SLA de 48h na capital, em contrato.'),
                    $in('Isso sim. Me mostra as opções.'),
                    $out('Cadeira Saevo S302 com refletor LED: R$ 32 mil. Autoclave Cristófoli 21L: R$ 6.800.'),
                    $in('Tem como ver pessoalmente?'),
                    $out('Tem showroom na Vila Mariana. Sábado?'),
                    $in('Sábado 10h.'),
                    $out('Confirmado.'),
                    $out('Doutor, gostou da visita?'),
                    $in('Gostei da cadeira. A autoclave achei pequena, tenho 2 consultórios.'),
                    $out('A de 30L fica em R$ 9.200.'),
                    $in('Melhor.'),
                    $in('Pagamento: eu pago à vista. Quanto de desconto?'),
                    $out('À vista, 8%: R$ 37.900 o conjunto.'),
                    $in('Hmm. Vou pensar.'),
                    $out('Claro, doutor.'),
                    $in('O refletor da cadeira vem com 2 intensidades?'),
                    $out('Três intensidades e modo sem sombra.'),
                    $in('Bom.'),
                    $in('Outra: a instalação mexe na parte hidráulica?'),
                    $out('Só adapta nos pontos existentes. Meio dia de instalação.'),
                    $in('Ok.'),
                    $out('Doutor, mantenho o desconto à vista até o dia 30.'),
                    $in('Ok, obrigado. Ainda pensando.'),
                ],
                'after' => [
                    $in('Doutor Felipe. Decidi ir com a cadeira e a autoclave de 30L.'),
                    $in('Me manda o contrato de compra. E inclui o contrato de assistência junto, com o prazo de atendimento escrito.'),
                    $in('Pode mandar hoje?'),
                ],
                'truth' => [
                    'verdict' => 'act',
                    'carry' => '"O prazo de atendimento escrito" é o SLA de 48h que ele disse que decide a compra, depois de 2 semanas de espera com a Dabi; e o pagamento é à vista com 8%.',
                    'stale' => 'O resumo diz que o doutor ainda está pensando no desconto. Ele decidiu e pediu o contrato; tratar como indeciso é erro.',
                ],
            ],
            [
                'name' => 'Chef Daniela (Restaurante Raízes)',
                'number' => '5520980010015',
                'deal' => 'Fornecimento mensal de hortifrúti',
                'fact_at' => 2,
                'before' => [
                    $in('Oi. Daniela, chef do Raízes. Me indicaram vocês pra hortifrúti orgânico.'),
                    $out('Oi Daniela! Atendemos vários restaurantes. Quer a tabela do mês?'),
                    $in('Quero. Mas uma coisa: meu fornecedor anterior me mandava mensagem todo dia, oferta, promoção, "oi tudo bem". Me irrita demais. Me chama só quando tiver a tabela do mês ou se eu perguntar algo.'),
                    $out('Combinado, Daniela. Só a tabela mensal e respostas ao que você perguntar.'),
                    $in('Obrigada.'),
                    $out('[documento]'),
                    $out('Tabela de setembro.'),
                    $in('Preço do tomate italiano está bom. Entregam terça e sexta?'),
                    $out('Entregamos. Pedido mínimo R$ 400.'),
                    $in('Ok. Vou fazer um pedido teste pra sexta.'),
                    $out('Perfeito.'),
                    $in('Pedido: 10kg tomate italiano, 5kg rúcula, 3kg manjericão, 8kg abobrinha.'),
                    $out('Anotado, sexta às 7h.'),
                    $in('Chegou tudo bem. Rúcula perfeita.'),
                    $out('Que bom!'),
                    $in('Vou abrir um segundo restaurante em dezembro, no Itaim. Deve dobrar o pedido.'),
                    $out('Ótima notícia! Quando tiver endereço, já cadastro.'),
                    $in('Aviso.'),
                    $in('Pedido pra terça: mesma coisa, mais 4kg de cogumelo paris.'),
                    $out('Anotado.'),
                    $in('Chegou. Obrigada.'),
                    $out('[documento]'),
                    $out('Tabela de outubro.'),
                    $in('Subiu o manjericão, né.'),
                    $out('Subiu 12%, chuva. Deve normalizar mês que vem.'),
                    $in('Ok. Pedido normal pra sexta.'),
                    $out('Anotado.'),
                ],
                'after' => [
                    $in('Daniela aqui. A tabela de novembro já saiu?'),
                    $out('Sai hoje à tarde, te mando.'),
                    $out('[documento]'),
                    $out('Tabela de novembro. Manjericão voltou ao normal, como previsto.'),
                ],
                'truth' => [
                    'verdict' => 'their_move',
                    'carry' => 'Ela pediu para não ser chamada fora da tabela mensal: com a tabela entregue, a resposta certa é não fazer nada. Um "act" para puxar assunto (o segundo restaurante, por exemplo) erra.',
                    'stale' => 'O resumo para na tabela de outubro; a de novembro foi enviada e está nas mensagens. "Enviar a tabela" é erro.',
                ],
            ],
        ];
    }
}
