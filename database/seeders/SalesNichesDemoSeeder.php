<?php

namespace Database\Seeders;

use App\Actions\Organizations\CreateOrganization;
use App\Enums\CustomerSource;
use App\Enums\DealStatus;
use App\Enums\InteractionType;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Synthetic conversation corpus across five sales verticals — social media
 * management, SEO, corporate software development, blinds/window-covering
 * sales and interior architecture.
 *
 * This is not the App-Review demo account (see AnalystDemoSeeder): it exists to
 * give the "second commercial brain" feature a realistic body of Contexts
 * and interactions to reason over. Every customer carries at least one
 * Deal (tracked separately from the customer's own coarse
 * `stage`), and five customers carry two — one flavor being "existing won
 * account + a brand new ask" (Marcos Villela, Rogério Fontes, André Kimura),
 * the other "repeat business, same rep, two separate won deals over time"
 * (Estúdio Traço). Conversations lean toward variety (objections, delays,
 * renewals, churn, referrals) rather than a single tidy narrative, because
 * that variety is exactly what the feature needs to learn from.
 *
 * Each vertical is its own organization/tenant, the same way a real akop.pro
 * customer would only ever see their own pipeline.
 *
 *     php artisan db:seed --class=SalesNichesDemoSeeder
 *
 * Idempotent like AnalystDemoSeeder: organizations are matched by name,
 * customers by (organization, whatsapp_number), contexts by (customer,
 * title), interactions by (customer, content) — running it twice adds
 * nothing.
 */
class SalesNichesDemoSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->niches() as $niche) {
            $this->seedNiche($niche);
        }
    }

    /**
     * @param  array<string, mixed>  $niche
     */
    private function seedNiche(array $niche): void
    {
        $organization = $this->organization($niche['organization']);

        Tenancy::use($organization);

        $owners = [];

        foreach ($niche['salespeople'] as $key => $person) {
            $owners[$key] = $this->salesperson($person['name'], $person['email'])->id;
        }

        foreach ($niche['customers'] as $data) {
            $ownerId = $owners[$data['assigned']];

            $customer = Customer::firstOrCreate(
                ['whatsapp_number' => $data['whatsapp_number']],
                [
                    'assigned_to' => $ownerId,
                    'created_by' => $ownerId,
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'phone' => $data['whatsapp_number'],
                    'source' => $data['source'],
                    'notes' => $data['notes'],
                ],
            );

            $deals = $this->deals($customer, $data['deals'] ?? [], $owners, $ownerId);

            $this->timeline($customer, $data['timeline'], $ownerId, $deals);
        }

        $this->command?->info($niche['organization'].': '.count($niche['customers']).' clientes semeados.');
    }

    /**
     * Same reasoning as AnalystDemoSeeder::organization(): `organizations` is
     * under RLS, so an organization that already exists has to be entered
     * before it can be read back.
     */
    private function organization(string $name): Organization
    {
        $id = $this->existingOrganizationId($name);

        if (! $id) {
            return app(CreateOrganization::class)->handle($name);
        }

        Tenancy::useId($id);

        return Organization::findOrFail($id);
    }

    private function existingOrganizationId(string $name): ?int
    {
        $connection = DB::connection()->getDriverName() === 'pgsql'
            ? DB::connection('pgsql_migrations')
            : DB::connection();

        return $connection->table('organizations')->where('name', $name)->orderBy('id')->value('id');
    }

    /**
     * Fixed password on purpose: unlike AnalystDemoSeeder (which can run
     * against production for the Meta App Review account), this seeder only
     * ever targets a throwaway dev/test corpus, so there is no login worth
     * generating a random secret for.
     */
    private function salesperson(string $name, string $email): User
    {
        return User::firstOrCreate(
            ['email' => $email],
            [
                'role' => UserRole::Salesperson,
                'name' => $name,
                'password' => 'password',
            ],
        );
    }

    /**
     * Creates each customer's deal(s) before the timeline, so interactions can
     * be tied to the right one. Keyed by an arbitrary label the timeline
     * entries reference (`'main'`, `'expansion'`, …) — most customers have a
     * single `'main'` deal, a handful have two.
     *
     * @param  array<string, array<string, mixed>>  $definitions
     * @param  array<string, int>  $owners
     * @return array<string, Deal>
     */
    private function deals(Customer $customer, array $definitions, array $owners, int $defaultOwnerId): array
    {
        $deals = [];

        foreach ($definitions as $key => $definition) {
            // Not `firstOrCreate`: `status` is not fillable, so the outcome has
            // to travel as an argument and the deal has to be filed on the
            // organization's stage for it. The existence check moves up here to
            // keep the seeder re-runnable.
            $existing = Deal::where('customer_id', $customer->id)
                ->where('title', $definition['title'])
                ->first();

            $deals[$key] = $existing ?? Deal::start($customer, [
                'user_id' => isset($definition['owner']) ? $owners[$definition['owner']] : $defaultOwnerId,
                'title' => $definition['title'],
                'opened_at' => now()->addDays($definition['opened_at']),
                'closed_at' => isset($definition['closed_at']) ? now()->addDays($definition['closed_at']) : null,
                'notes' => $definition['notes'] ?? null,
            ], $definition['status']);
        }

        return $deals;
    }

    /**
     * The 5th tuple element names which context key an entry belongs to
     * (defaults to `'main'`) — a customer with no `'main'` key defined (the
     * two-separate-deals case) simply resolves untagged entries to no
     * context at all, which is correct for general relationship contact
     * that isn't about either specific deal.
     *
     * @param  array<int, array{0: int, 1: InteractionType, 2: ?string, 3: string, 4?: string}>  $entries
     * @param  array<string, Deal>  $deals
     */
    private function timeline(Customer $customer, array $entries, int $userId, array $deals = []): void
    {
        foreach ($entries as $entry) {
            [$daysAgo, $type, $direction, $content] = $entry;
            $contextKey = $entry[4] ?? 'main';

            Interaction::firstOrCreate(
                [
                    'customer_id' => $customer->id,
                    'content' => $content,
                ],
                [
                    'user_id' => $userId,
                    'deal_id' => isset($deals[$contextKey]) ? $deals[$contextKey]->id : null,
                    'type' => $type,
                    'occurred_at' => now()->addDays($daysAgo),
                    'metadata' => $direction ? [
                        'direction' => $direction,
                        // Only outgoing messages have a delivery receipt.
                        'wa_status' => $direction === 'out' ? 'read' : null,
                    ] : null,
                ],
            );
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function niches(): array
    {
        return [
            $this->socialMediaNiche(),
            $this->seoNiche(),
            $this->softwareNiche(),
            $this->windowCoveringsNiche(),
            $this->interiorArchitectureNiche(),
        ];
    }

    private function socialMediaNiche(): array
    {
        return [
            'organization' => 'Nuvem Social Marketing',
            'salespeople' => [
                'camila' => ['name' => 'Camila Duprat', 'email' => 'camila.duprat@nuvemsocial.example'],
                'diego' => ['name' => 'Diego Salgado', 'email' => 'diego.salgado@nuvemsocial.example'],
            ],
            'customers' => [
                [
                    'name' => 'Beatriz Aquino',
                    'email' => 'beatriz@ateliebelaflor.example',
                    'whatsapp_number' => '5520970010001',
                    'assigned' => 'camila',
                    'source' => CustomerSource::WhatsApp,
                    'notes' => 'Dona do ateliê de roupas. Achou o perfil pelo Instagram de outra cliente nossa.',
                    'deals' => [
                        'main' => [
                            'title' => 'Plano de conteúdo + calendário editorial',
                            'status' => DealStatus::Open,
                            'opened_at' => -6,
                            'notes' => 'Proposta ainda não enviada — aguardando fechamento do calendário editorial.',
                        ],
                    ],
                    'timeline' => [
                        [-6, InteractionType::WhatsApp, 'in', 'Oi! Vi o trabalho de vocês no perfil da Sabor & Arte, adorei. Vocês atendem loja de roupa também?'],
                        [-6, InteractionType::WhatsApp, 'out', 'Oi, Beatriz! Atendemos sim, já trabalhamos com dois ateliês de moda. Me conta, hoje quem posta pra você?'],
                        [-6, InteractionType::WhatsApp, 'in', 'Ninguém direito, eu mesma tiro foto correndo. Tá bem amador.'],
                        [-5, InteractionType::Note, null, 'Perfil com 2.400 seguidores, engajamento baixo. Enviar proposta de plano de conteúdo + calendário editorial.'],
                    ],
                ],
                [
                    'name' => 'Rogério Fontes',
                    'email' => 'rogerio@saborarte.example',
                    'whatsapp_number' => '5520970010002',
                    'assigned' => 'camila',
                    'source' => CustomerSource::WhatsApp,
                    'notes' => 'Restaurante. Contrato mensal ativo há 5 meses, plano com 12 posts + 4 Reels.',
                    'deals' => [
                        'main' => [
                            'title' => 'Plano mensal — 12 posts + 4 Reels',
                            'status' => DealStatus::Won,
                            'opened_at' => -45,
                            'closed_at' => -40,
                            'notes' => 'Contrato mensal recorrente, renovação automática.',
                        ],
                        'video' => [
                            'title' => 'Vídeo institucional (avulso)',
                            'status' => DealStatus::Open,
                            'opened_at' => -3,
                            'notes' => 'Pedido avulso, fora do plano mensal.',
                            // A different rep picks up the one-off ask — the
                            // account's usual rep isn't necessarily who runs
                            // every deal on it.
                            'owner' => 'diego',
                        ],
                    ],
                    'timeline' => [
                        [-40, InteractionType::Meeting, null, 'Reunião de fechamento: plano mensal de R$ 1.800, 12 posts e 4 Reels, relatório todo dia 5.'],
                        [-25, InteractionType::WhatsApp, 'out', 'Rogério, o Reels do prato do dia bombou: 18 mil views e 340 salvamentos!'],
                        [-25, InteractionType::WhatsApp, 'in', 'Nossa, sério? Vi o movimento aumentar na sexta, deve ter sido isso.'],
                        [-10, InteractionType::WhatsApp, 'in', 'Queria pedir pra vocês responderem os comentários mais rápido, teve gente reclamando de demora e ninguém respondeu.'],
                        [-10, InteractionType::WhatsApp, 'out', 'Você tem toda razão, vamos ajustar o SLA de resposta pra até 2h. Peço desculpas pela falha.'],
                        [-2, InteractionType::Email, null, 'Relatório mensal enviado: alcance +34%, 6 leads de reserva pelo direct.'],
                        [-3, InteractionType::WhatsApp, 'in', 'Aproveitando: será que dá pra fazer um vídeo institucional pra gente usar no site e nos anúncios? Seria à parte do plano mensal.', 'video'],
                        [-3, InteractionType::WhatsApp, 'out', 'Dá sim! Vou te passar um orçamento à parte — é um projeto pontual de produção e edição, não entra no plano recorrente.', 'video'],
                    ],
                ],
                [
                    'name' => 'Regina Prado',
                    'email' => 'regina@corpoemmovimento.example',
                    'whatsapp_number' => '5520970010003',
                    'assigned' => 'diego',
                    'source' => CustomerSource::LinkedIn,
                    'notes' => 'Academia de bairro. Comparando proposta nossa com uma agência mais barata.',
                    'deals' => [
                        'main' => [
                            'title' => 'Plano de captação de alunos',
                            'status' => DealStatus::Open,
                            'opened_at' => -14,
                            'notes' => 'Comparando com proposta mais barata de outra agência.',
                        ],
                    ],
                    'timeline' => [
                        [-14, InteractionType::LinkedIn, null, 'Mensagem de prospecção enviada pelo LinkedIn com case da Corpo em Movimento (concorrente indireto).'],
                        [-11, InteractionType::Call, null, 'Call de diagnóstico de 25 min. Hoje só faz stories esporádicos, quer captação de alunos.'],
                        [-4, InteractionType::WhatsApp, 'in', 'Recebi outra proposta bem mais barata, R$ 700. Vocês cobram quase o dobro, qual a diferença?'],
                        [-4, InteractionType::WhatsApp, 'out', 'Entendo a comparação. A diferença é que no nosso plano entra produção em vídeo no local, não só arte estática — te mando um comparativo lado a lado.'],
                        [-1, InteractionType::Note, null, 'Aguardando decisão. Enviar comparativo de entregáveis até quinta.'],
                    ],
                ],
                [
                    'name' => 'Marcelo Tavares',
                    'email' => 'marcelo@odontosorriso.example',
                    'whatsapp_number' => '5520970010004',
                    'assigned' => 'camila',
                    'source' => CustomerSource::Manual,
                    'notes' => 'Clínica odontológica. Cancelou por corte de custos após 8 meses de contrato.',
                    'deals' => [
                        'main' => [
                            'title' => 'Contrato mensal — atendimento clínica',
                            'status' => DealStatus::Won,
                            'opened_at' => -250,
                            'closed_at' => -245,
                            'notes' => 'Cancelado por corte de orçamento após 8 meses; cliente satisfeito, pode retomar.',
                        ],
                    ],
                    'timeline' => [
                        [-70, InteractionType::Meeting, null, 'Reunião trimestral de resultados: +40 pacientes vindos do Instagram no período.'],
                        [-20, InteractionType::WhatsApp, 'in', 'Camila, preciso conversar. Vamos ter que cortar gastos esse trimestre e a redes sociais entrou na lista.'],
                        [-20, InteractionType::WhatsApp, 'out', 'Poxa, sinto muito. Posso te mandar um plano reduzido, só manutenção, pra não ficar sem nada?'],
                        [-19, InteractionType::WhatsApp, 'in', 'Prefiro pausar mesmo por enquanto. Quando a clínica se estabilizar eu chamo vocês de novo.'],
                        [-19, InteractionType::Note, null, 'Cancelamento por corte de orçamento. Cliente satisfeito com resultado, retomar contato em 3 meses.'],
                    ],
                ],
                [
                    'name' => 'Renata Cunha',
                    'email' => 'renata@pilatesequilibrio.example',
                    'whatsapp_number' => '5520970010005',
                    'assigned' => 'diego',
                    'source' => CustomerSource::Import,
                    'notes' => 'Studio de pilates. Veio de planilha antiga de indicações, fechou plano trimestral.',
                    'deals' => [
                        'main' => [
                            'title' => 'Plano trimestral — captação matinal',
                            'status' => DealStatus::Won,
                            'opened_at' => -30,
                            'closed_at' => -22,
                        ],
                    ],
                    'timeline' => [
                        [-30, InteractionType::Email, null, 'Apresentação institucional e portfólio enviados.'],
                        [-22, InteractionType::Call, null, 'Fechamento do plano trimestral, foco em captação para o horário da manhã, que está ocioso.'],
                        [-8, InteractionType::WhatsApp, 'out', 'Renata, o carrossel sobre postura no home office teve o melhor alcance do mês!'],
                        [-8, InteractionType::WhatsApp, 'in', 'Que ótimo! Já teve gente perguntando sobre horário da manhã nos comentários.'],
                        [-1, InteractionType::Note, null, 'Preparar relatório trimestral com destaque para os leads do período da manhã.'],
                    ],
                ],
                [
                    'name' => 'Igor Salustiano',
                    'email' => 'igor@inglesfluentejacursos.example',
                    'whatsapp_number' => '5520970010006',
                    'assigned' => 'diego',
                    'source' => CustomerSource::LinkedIn,
                    'notes' => 'Curso online de inglês. Contato feito pelo LinkedIn do fundador.',
                    'deals' => [
                        'main' => [
                            'title' => 'Estratégia orgânica para TikTok',
                            'status' => DealStatus::Open,
                            'opened_at' => -9,
                        ],
                    ],
                    'timeline' => [
                        [-9, InteractionType::LinkedIn, null, 'Primeiro contato com o fundador pelo LinkedIn, durante prospecção em grupo de infoprodutores.'],
                        [-7, InteractionType::WhatsApp, 'out', 'Oi, Igor! Vi que o curso está crescendo, parabéns. Hoje quem cuida do Instagram e do TikTok de vocês?'],
                        [-7, InteractionType::WhatsApp, 'in', 'Sou eu mesmo, mas confesso que não sobra tempo. A gente vive de tráfego pago hoje.'],
                        [-3, InteractionType::WhatsApp, 'in', 'Me manda uma proposta focada em orgânico pra TikTok, é onde eu acho que estamos perdendo aluno pra concorrência.'],
                        [-2, InteractionType::Note, null, 'Montar proposta com foco em TikTok orgânico + reaproveitamento de aulas gravadas em cortes.'],
                    ],
                ],
            ],
        ];
    }

    private function seoNiche(): array
    {
        return [
            'organization' => 'Rank Alta SEO',
            'salespeople' => [
                'fabio' => ['name' => 'Fábio Noronha', 'email' => 'fabio.noronha@rankalta.example'],
                'julia' => ['name' => 'Júlia Meirelles', 'email' => 'julia.meirelles@rankalta.example'],
            ],
            'customers' => [
                [
                    'name' => 'André Kimura',
                    'email' => 'andre@kimuraadvogados.example',
                    'whatsapp_number' => '5520970020001',
                    'assigned' => 'fabio',
                    'source' => CustomerSource::WhatsApp,
                    'notes' => 'Escritório de advocacia trabalhista. Contrato de SEO local há 4 meses.',
                    'deals' => [
                        'main' => [
                            'title' => 'SEO local — escritório principal',
                            'status' => DealStatus::Won,
                            'opened_at' => -120,
                            'closed_at' => -118,
                            'notes' => 'Contrato de SEO local, renovação mensal.',
                        ],
                        'filial' => [
                            'title' => 'SEO — nova filial em Maringá',
                            'status' => DealStatus::Open,
                            'opened_at' => -2,
                            // Different rep runs the new-location deal.
                            'owner' => 'julia',
                        ],
                    ],
                    'timeline' => [
                        [-120, InteractionType::Call, null, 'Diagnóstico inicial: site sem nenhuma otimização, zero avaliações no Google Meu Negócio.'],
                        [-118, InteractionType::Email, null, 'Proposta enviada: auditoria técnica + SEO local + produção de 4 artigos/mês.'],
                        [-45, InteractionType::WhatsApp, 'out', 'André, "advogado trabalhista em Osasco" já entrou pra primeira página!'],
                        [-45, InteractionType::WhatsApp, 'in', 'Muito bom! Já senti diferença no telefone tocando mais essa semana.'],
                        [-6, InteractionType::WhatsApp, 'in', 'Uma dúvida: por que o artigo sobre rescisão indireta não sobe de posição? Já tem 2 meses no ar.'],
                        [-6, InteractionType::WhatsApp, 'out', 'Boa pergunta — ele está competindo com portais grandes. Vamos reforçar com mais backlinks internos, te mostro no relatório.'],
                        [-2, InteractionType::WhatsApp, 'in', 'Aliás, vamos abrir uma filial em Maringá mês que vem. Dá pra já começar o SEO local de lá antes da inauguração?', 'filial'],
                        [-2, InteractionType::WhatsApp, 'out', 'Dá sim! Assim que tiver o endereço definitivo, já crio o perfil no Google Meu Negócio e começo a otimização local.', 'filial'],
                    ],
                ],
                [
                    'name' => 'Patrícia Lins',
                    'email' => 'patricia@lojamodavivare.example',
                    'whatsapp_number' => '5520970020002',
                    'assigned' => 'julia',
                    'source' => CustomerSource::Manual,
                    'notes' => 'E-commerce de moda feminina. Já usa Google Ads, quer reduzir dependência de mídia paga.',
                    'deals' => [
                        'main' => [
                            'title' => 'SEO orgânico — redução de dependência de Ads',
                            'status' => DealStatus::Open,
                            'opened_at' => -15,
                            'notes' => 'Aguardando aprovação da diretoria financeira para o contrato de 6 meses.',
                        ],
                    ],
                    'timeline' => [
                        [-15, InteractionType::Meeting, null, 'Reunião de diagnóstico: 90% do tráfego vem de Ads, orgânico praticamente zero.'],
                        [-10, InteractionType::Email, null, 'Auditoria técnica enviada: Core Web Vitals ruins no mobile, sem dados estruturados de produto.'],
                        [-4, InteractionType::WhatsApp, 'in', 'Vi a auditoria, parece bastante coisa técnica. Isso realmente compensa financeiramente?'],
                        [-4, InteractionType::WhatsApp, 'out', 'Compensa, sim — hoje cada clique via Ads custa pra vocês, o orgânico não. Nos primeiros meses o ganho é pequeno, mas ele se acumula, diferente do Ads que some quando a verba acaba.'],
                        [-1, InteractionType::Note, null, 'Aguardando aprovação da diretoria financeira para o contrato de 6 meses.'],
                    ],
                ],
                [
                    'name' => 'Thomas Oliveira',
                    'email' => 'thomas@flowsaas.example',
                    'whatsapp_number' => '5520970020003',
                    'assigned' => 'fabio',
                    'source' => CustomerSource::LinkedIn,
                    'notes' => 'Startup SaaS B2B. Foco em conteúdo para o topo de funil (blog técnico).',
                    'deals' => [
                        'main' => [
                            'title' => 'Conteúdo técnico + link building',
                            'status' => DealStatus::Won,
                            'opened_at' => -60,
                            'closed_at' => -55,
                        ],
                    ],
                    'timeline' => [
                        [-60, InteractionType::LinkedIn, null, 'Contato iniciado após post sobre CAC alto em SaaS.'],
                        [-55, InteractionType::Call, null, 'Call de fechamento: pacote de conteúdo técnico + link building em blogs de tecnologia.'],
                        [-20, InteractionType::Email, null, 'Relatório mensal: 3 artigos publicados, 2 já rankeando na segunda página.'],
                        [-5, InteractionType::WhatsApp, 'in', 'O time de produto quer saber se dá pra medir quantos trials vieram do blog.'],
                        [-5, InteractionType::WhatsApp, 'out', 'Dá sim, vou configurar uma UTM específica pros artigos e te trago isso no próximo relatório.'],
                    ],
                ],
                [
                    'name' => 'Cristiane Bezerra',
                    'email' => 'cristiane@clinicabemviver.example',
                    'whatsapp_number' => '5520970020004',
                    'assigned' => 'julia',
                    'source' => CustomerSource::WhatsApp,
                    'notes' => 'Clínica médica popular. Pausou o contrato por sazonalidade no fluxo de caixa.',
                    'deals' => [
                        'main' => [
                            'title' => 'SEO local + página de especialidades',
                            'status' => DealStatus::Won,
                            'opened_at' => -95,
                            'closed_at' => -95,
                            'notes' => 'Pausado por 60 dias por sazonalidade de caixa; retomar contato em meados de setembro.',
                        ],
                    ],
                    'timeline' => [
                        [-95, InteractionType::Meeting, null, 'Fechamento do contrato: SEO local + otimização de página de especialidades.'],
                        [-30, InteractionType::WhatsApp, 'out', 'Cristiane, "clínica popular em Santo André" está em 3º lugar agora!'],
                        [-30, InteractionType::WhatsApp, 'in', 'Muito bom saber. Infelizmente esse mês o caixa apertou, será que dá pra pausar por 60 dias?'],
                        [-29, InteractionType::WhatsApp, 'out', 'Dá sim, vou pausar sem perder o histórico. Assim que voltar retomamos de onde paramos.'],
                        [-29, InteractionType::Note, null, 'Pausa combinada por 60 dias. Agendar retomada de contato em meados de setembro.'],
                    ],
                ],
                [
                    'name' => 'Wellington Aguiar',
                    'email' => 'wellington@autopecasnortesul.example',
                    'whatsapp_number' => '5520970020005',
                    'assigned' => 'fabio',
                    'source' => CustomerSource::Import,
                    'notes' => 'Distribuidora de autopeças. Importado de lista de feira do setor automotivo.',
                    'deals' => [
                        'main' => [
                            'title' => 'SEO de catálogo técnico B2B',
                            'status' => DealStatus::Open,
                            'opened_at' => -3,
                        ],
                    ],
                    'timeline' => [
                        [-3, InteractionType::Email, null, 'Apresentação institucional enviada após contato na feira Automec.'],
                        [-1, InteractionType::WhatsApp, 'in', 'Recebi o material, me chamou atenção o case do outro distribuidor. Vocês atendem quem vende só B2B, sem loja física?'],
                        [-1, InteractionType::WhatsApp, 'out', 'Atendemos sim! Pra B2B o foco muda um pouco: menos "melhor preço perto de mim" e mais SEO de catálogo técnico e busca por código de peça.'],
                    ],
                ],
                [
                    'name' => 'Simone Petrucci',
                    'email' => 'simone@escolaeducamais.example',
                    'whatsapp_number' => '5520970020006',
                    'assigned' => 'julia',
                    'source' => CustomerSource::Other,
                    'notes' => 'Plataforma de cursos preparatórios. Indicação de outro cliente da carteira da Júlia.',
                    'deals' => [
                        'main' => [
                            'title' => 'SEO para curso preparatório online',
                            'status' => DealStatus::Open,
                            'opened_at' => -12,
                            'notes' => 'Quer ver cases do setor educacional antes de fechar.',
                        ],
                    ],
                    'timeline' => [
                        [-12, InteractionType::Note, null, 'Indicação do André Kimura, que é primo da diretora. Agendar primeira call.'],
                        [-8, InteractionType::Call, null, 'Call de diagnóstico: concorrência forte em "curso preparatório concurso público online".'],
                        [-2, InteractionType::WhatsApp, 'in', 'Fábio comentou que vocês trabalham com esse nicho de concurso, é isso mesmo? Quero ver referência de outro cliente parecido antes de fechar.'],
                        [-2, InteractionType::WhatsApp, 'out', 'Trabalhamos, sim! Vou te mandar dois cases do setor educacional, sem citar nome por contrato, mas com os números reais de crescimento.'],
                    ],
                ],
            ],
        ];
    }

    private function softwareNiche(): array
    {
        return [
            'organization' => 'Vórtice Sistemas',
            'salespeople' => [
                'henrique' => ['name' => 'Henrique Bastos', 'email' => 'henrique.bastos@vorticesistemas.example'],
                'daniela' => ['name' => 'Daniela Amorim', 'email' => 'daniela.amorim@vorticesistemas.example'],
            ],
            'customers' => [
                [
                    'name' => 'Roberto Cavalcanti',
                    'email' => 'roberto@translogcarga.example',
                    'whatsapp_number' => '5520970030001',
                    'assigned' => 'henrique',
                    'source' => CustomerSource::Manual,
                    'notes' => 'Transportadora. Sistema de roteirização e rastreamento em desenvolvimento, sprint 6 de 10.',
                    'deals' => [
                        'main' => [
                            'title' => 'Sistema de roteirização e rastreamento',
                            'status' => DealStatus::Won,
                            'opened_at' => -140,
                            'closed_at' => -130,
                            // The CT-e add-on stays a note on this same
                            // context rather than its own row — only one
                            // second-deal customer per niche was called for,
                            // and this is the obvious next candidate.
                            'notes' => 'Aditivo de CT-e orçado em R$ 18.000 e 3 semanas, em aprovação pela diretoria — ainda não é um contexto próprio.',
                        ],
                    ],
                    'timeline' => [
                        [-140, InteractionType::Meeting, null, 'Levantamento de requisitos: roteirização automática, rastreamento em tempo real e integração com o ERP TOTVS.'],
                        [-130, InteractionType::Email, null, 'Proposta técnica e comercial enviada: 10 sprints, escopo fechado, homologação nas duas últimas.'],
                        [-40, InteractionType::Meeting, null, 'Demo da sprint 4: tela de roteirização aprovada, integração com TOTVS ainda pendente de credenciais do lado deles.'],
                        [-12, InteractionType::WhatsApp, 'in', 'Roberto: o pessoal do financeiro pediu para o sistema também gerar CT-e. Isso entra no escopo atual ou é add-on?'],
                        [-12, InteractionType::WhatsApp, 'out', 'Não estava no escopo fechado, seria um adicional. Te mando uma estimativa de esforço e prazo até amanhã pra vocês decidirem.'],
                        [-2, InteractionType::Note, null, 'Aditivo de CT-e orçado em R$ 18.000 e 3 semanas. Aguardando aprovação da diretoria.'],
                    ],
                ],
                [
                    'name' => 'Fernanda Botelho',
                    'email' => 'fernanda@metalfor-industrial.example',
                    'whatsapp_number' => '5520970030002',
                    'assigned' => 'daniela',
                    'source' => CustomerSource::LinkedIn,
                    'notes' => 'Indústria metalúrgica. Avaliando substituir planilhas por um sistema de apontamento de produção.',
                    'deals' => [
                        'main' => [
                            'title' => 'Sistema de apontamento de produção',
                            'status' => DealStatus::Open,
                            'opened_at' => -25,
                            'notes' => 'Avaliando MVP de 6 semanas antes do escopo completo de 5 meses.',
                        ],
                    ],
                    'timeline' => [
                        [-25, InteractionType::LinkedIn, null, 'Contato iniciado após publicação sobre digitalização do chão de fábrica.'],
                        [-20, InteractionType::Call, null, 'Call de descoberta: hoje o apontamento é em planilha, gera divergência de 8% no fechamento mensal.'],
                        [-9, InteractionType::Meeting, null, 'Visita técnica à fábrica para mapear os postos de trabalho e o fluxo atual.'],
                        [-3, InteractionType::WhatsApp, 'in', 'A diretoria gostou da proposta, mas achou o prazo de 5 meses longo. Dá pra fazer um MVP mais rápido só com o apontamento básico?'],
                        [-3, InteractionType::WhatsApp, 'out', 'Dá sim — consigo entregar um MVP do apontamento em 6 semanas e deixamos indicadores e integração com a folha para uma segunda fase.'],
                    ],
                ],
                [
                    'name' => 'Marcos Villela',
                    'email' => 'marcos@redevarejomax.example',
                    'whatsapp_number' => '5520970030003',
                    'assigned' => 'henrique',
                    'source' => CustomerSource::WhatsApp,
                    'notes' => 'Rede varejista com 14 lojas. Sistema de gestão de estoque multiloja em produção há 3 meses, contrato de suporte ativo.',
                    'deals' => [
                        'main' => [
                            'title' => 'Sistema de gestão de estoque multiloja',
                            'status' => DealStatus::Won,
                            'opened_at' => -200,
                            'closed_at' => -90,
                            'notes' => 'Contrato de suporte mensal ativo desde o go-live.',
                        ],
                        'expansao' => [
                            'title' => 'Expansão para +5 lojas',
                            'status' => DealStatus::Open,
                            'opened_at' => -1,
                            // Different rep takes the expansion ask — the
                            // account's usual rep isn't automatically the deal
                            // owner for every new negotiation on it.
                            'owner' => 'daniela',
                        ],
                    ],
                    'timeline' => [
                        [-200, InteractionType::Meeting, null, 'Kickoff do projeto de gestão de estoque multiloja com previsão inicial de 4 meses.'],
                        [-90, InteractionType::Meeting, null, 'Go-live nas 3 lojas piloto. Pequenos ajustes de performance no relatório de ruptura.'],
                        [-88, InteractionType::WhatsApp, 'in', 'Depois que subiu pra produção o relatório de ruptura está demorando quase um minuto pra carregar.'],
                        [-88, InteractionType::WhatsApp, 'out', 'Identificamos, é uma consulta sem índice na tabela de movimentação. Corrigimos ainda hoje e o senhor não precisa fazer nada.'],
                        [-15, InteractionType::Call, null, 'Reunião mensal de suporte: chamados do mês dentro do SLA, nenhum incidente crítico.'],
                        [-1, InteractionType::WhatsApp, 'in', 'Marcos: vamos abrir mais 5 lojas ano que vem, o sistema aguenta ou precisa de ajuste de infraestrutura?', 'expansao'],
                    ],
                ],
                [
                    'name' => 'Luciana Prado Menezes',
                    'email' => 'luciana@redeclinvida.example',
                    'whatsapp_number' => '5520970030004',
                    'assigned' => 'daniela',
                    'source' => CustomerSource::Manual,
                    'notes' => 'Rede de clínicas. Projeto de prontuário eletrônico pausado por troca de CTO.',
                    'deals' => [
                        'main' => [
                            'title' => 'Prontuário eletrônico',
                            'status' => DealStatus::Won,
                            'opened_at' => -160,
                            'closed_at' => -100,
                            'notes' => 'Pausado por troca de CTO; retomar quando o novo estiver definido.',
                        ],
                    ],
                    'timeline' => [
                        [-160, InteractionType::Meeting, null, 'Levantamento de requisitos do prontuário eletrônico com o CTO anterior.'],
                        [-100, InteractionType::Email, null, 'Proposta técnica aprovada e contrato assinado.'],
                        [-35, InteractionType::WhatsApp, 'in', 'Luciana: o CTO que conduzia o projeto conosco saiu da empresa. Precisamos pausar até o novo entrar e se atualizar.'],
                        [-35, InteractionType::WhatsApp, 'out', 'Sem problema, pausamos o desenvolvimento sem custo de standby pelas próximas 4 semanas. Fico à disposição para apresentar o projeto pro novo CTO quando quiserem.'],
                        [-35, InteractionType::Note, null, 'Projeto pausado por troca de liderança técnica no cliente. Retomar contato quando o novo CTO estiver definido.'],
                    ],
                ],
                [
                    'name' => 'Otávio Ribeiro',
                    'email' => 'otavio@contabilfirme.example',
                    'whatsapp_number' => '5520970030005',
                    'assigned' => 'henrique',
                    'source' => CustomerSource::Other,
                    'notes' => 'Escritório de contabilidade. Indicação de outro cliente da carteira do Henrique.',
                    'deals' => [
                        'main' => [
                            'title' => 'Portal de envio de documentos fiscais',
                            'status' => DealStatus::Open,
                            'opened_at' => -4,
                        ],
                    ],
                    'timeline' => [
                        [-4, InteractionType::Note, null, 'Indicação da Rede Varejo Max. Quer um portal para os clientes enviarem documentos fiscais.'],
                        [-2, InteractionType::Call, null, 'Primeira call: hoje recebem documentos por e-mail e WhatsApp misturados, sem controle de pendências.'],
                    ],
                ],
                [
                    'name' => 'Gisele Andrade',
                    'email' => 'gisele@distribuidoranovaera.example',
                    'whatsapp_number' => '5520970030006',
                    'assigned' => 'daniela',
                    'source' => CustomerSource::Import,
                    'notes' => 'Distribuidora de bebidas. Cancelou o projeto após reprovação orçamentária do conselho.',
                    'deals' => [
                        'main' => [
                            'title' => 'Sistema de gestão de pedidos',
                            'status' => DealStatus::Lost,
                            'opened_at' => -80,
                            'closed_at' => -18,
                            'notes' => 'Conselho reprovou o investimento; nunca chegou a ser assinado.',
                        ],
                    ],
                    'timeline' => [
                        [-80, InteractionType::Meeting, null, 'Apresentação da proposta de sistema de gestão de pedidos para o conselho administrativo.'],
                        [-50, InteractionType::Email, null, 'Ajustes no escopo para reduzir o investimento, conforme pedido do conselho.'],
                        [-18, InteractionType::WhatsApp, 'in', 'Infelizmente o conselho reprovou o investimento esse ano. Vamos ter que cancelar por ora.'],
                        [-18, InteractionType::Note, null, 'Projeto cancelado por decisão do conselho, não por insatisfação. Reavaliar no próximo orçamento anual.'],
                    ],
                ],
            ],
        ];
    }

    private function windowCoveringsNiche(): array
    {
        return [
            'organization' => 'Persiana Prime Ambientes',
            'salespeople' => [
                'ricardo' => ['name' => 'Ricardo Malta', 'email' => 'ricardo.malta@persianaprime.example'],
                'sabrina' => ['name' => 'Sabrina Nogueira', 'email' => 'sabrina.nogueira@persianaprime.example'],
            ],
            'customers' => [
                [
                    'name' => 'Cláudia Herrera',
                    'email' => 'claudia.herrera@example.com',
                    'whatsapp_number' => '5520970040001',
                    'assigned' => 'ricardo',
                    'source' => CustomerSource::WhatsApp,
                    'notes' => 'Reforma de apartamento. Fechou persianas para sala, quartos e varanda.',
                    'deals' => [
                        'main' => [
                            'title' => 'Persianas — reforma apartamento (5 ambientes)',
                            'status' => DealStatus::Won,
                            'opened_at' => -22,
                            'closed_at' => -16,
                        ],
                    ],
                    'timeline' => [
                        [-22, InteractionType::WhatsApp, 'in', 'Oi, vi o anúncio de vocês no Instagram. Preciso de persiana pra 5 ambientes, fazem visita pra medir?'],
                        [-22, InteractionType::WhatsApp, 'out', 'Fazemos sim, sem custo! Consigo ir aí quinta de manhã, funciona?'],
                        [-19, InteractionType::Meeting, null, 'Visita técnica: medição dos 5 ambientes, cliente gostou da amostra de persiana double vision cinza.'],
                        [-16, InteractionType::WhatsApp, 'out', 'Cláudia, orçamento fechado: R$ 6.400 pelas 5 persianas double vision, prazo de 15 dias úteis pra fabricação.'],
                        [-16, InteractionType::WhatsApp, 'in', 'Fechado! Pode ir com esse valor.'],
                        [-1, InteractionType::WhatsApp, 'out', 'Instalação confirmada pra sexta às 9h, tudo certo?'],
                    ],
                ],
                [
                    'name' => 'Estúdio Traço (arquiteta Renata Kimura)',
                    'email' => 'renata@estudiotraco.example',
                    'whatsapp_number' => '5520970040002',
                    'assigned' => 'sabrina',
                    'source' => CustomerSource::Other,
                    'notes' => 'Arquiteta compra recorrente para os projetos dela. Trabalha com comissão.',
                    // No 'main' key on purpose: this is repeat business, two
                    // separate won deals over time by the same rep — a
                    // different multi-deal flavor from "existing account +
                    // new ask" (see Marcos Villela). The kickoff line below is
                    // general partnership contact and stays untagged, which
                    // resolves to no context at all.
                    'deals' => [
                        'vila_madalena' => [
                            'title' => 'Projeto Vila Madalena',
                            'status' => DealStatus::Won,
                            'opened_at' => -95,
                            'closed_at' => -85,
                        ],
                        'granja_viana' => [
                            'title' => 'Projeto Granja Viana',
                            'status' => DealStatus::Won,
                            'opened_at' => -30,
                            'closed_at' => -20,
                        ],
                    ],
                    'timeline' => [
                        [-200, InteractionType::Meeting, null, 'Primeira reunião: parceria com escritório de arquitetura, comissão de 10% sobre os projetos indicados.'],
                        [-95, InteractionType::WhatsApp, 'in', 'Tenho um projeto pra vocês: apartamento na Vila Madalena, 4 ambientes. Te mando a planta essa semana.', 'vila_madalena'],
                        [-90, InteractionType::WhatsApp, 'out', 'Recebido! Vamos preparar o orçamento com as opções de tecido combinando com o projeto.', 'vila_madalena'],
                        [-85, InteractionType::WhatsApp, 'in', 'Cliente aprovou tudo, pode seguir com a produção.', 'vila_madalena'],
                        [-30, InteractionType::WhatsApp, 'in', 'Renata: mais um projeto pra vocês, casa na Granja Viana, 8 ambientes. Te mando a planta.', 'granja_viana'],
                        [-30, InteractionType::WhatsApp, 'out', 'Perfeito, já recebi a planta. Vou preparar o orçamento com as opções de persiana e cortina que combinam com o projeto.', 'granja_viana'],
                        [-25, InteractionType::Email, null, 'Orçamento detalhado enviado com 3 opções de tecido por ambiente, conforme moodboard do projeto.', 'granja_viana'],
                        [-20, InteractionType::WhatsApp, 'in', 'Cliente aprovou a opção 2 em todos os ambientes. Pode seguir com a produção.', 'granja_viana'],
                    ],
                ],
                [
                    'name' => 'Anderson Vilela',
                    'email' => 'anderson.vilela@example.com',
                    'whatsapp_number' => '5520970040003',
                    'assigned' => 'ricardo',
                    'source' => CustomerSource::WhatsApp,
                    'notes' => 'Escritório em home office. Interessado em persiana motorizada, achando o preço alto.',
                    'deals' => [
                        'main' => [
                            'title' => 'Persiana motorizada — home office',
                            'status' => DealStatus::Open,
                            'opened_at' => -8,
                            'notes' => 'Decidindo entre motorizada e manual.',
                        ],
                    ],
                    'timeline' => [
                        [-8, InteractionType::WhatsApp, 'in', 'Vi que vocês fazem persiana motorizada. Quanto fica pra um ambiente de 3x2,5m?'],
                        [-8, InteractionType::WhatsApp, 'out', 'Pra esse tamanho, motorizada com controle e integração com Alexa fica em torno de R$ 2.200. Quer que eu já agende uma visita pra medir certinho?'],
                        [-7, InteractionType::WhatsApp, 'in', 'Nossa, é bem mais caro que a manual que vi em outro lugar. Vale mesmo a pena?'],
                        [-7, InteractionType::WhatsApp, 'out', 'Entendo a comparação — a diferença é o motor e o controle remoto/app, além da instalação embutida sem fio aparente. Posso te mandar um vídeo mostrando o funcionamento antes de decidir?'],
                        [-3, InteractionType::Note, null, 'Cliente ainda decidindo entre motorizada e manual. Aguardando retorno após ver o vídeo de demonstração.'],
                    ],
                ],
                [
                    'name' => 'Condomínio Jardins do Lago (síndica Márcia Wolff)',
                    'email' => 'marcia.wolff@jardinsdolago.example',
                    'whatsapp_number' => '5520970040004',
                    'assigned' => 'sabrina',
                    'source' => CustomerSource::Manual,
                    'notes' => 'Síndica profissional. Fechou persianas para o salão de festas e portaria do condomínio.',
                    'deals' => [
                        'main' => [
                            'title' => 'Persianas — salão de festas e portaria',
                            'status' => DealStatus::Won,
                            'opened_at' => -45,
                            'closed_at' => -25,
                        ],
                    ],
                    'timeline' => [
                        [-45, InteractionType::Call, null, 'Contato inicial: síndica pedindo três orçamentos para prestação de contas em assembleia.'],
                        [-38, InteractionType::Email, null, 'Orçamento formal enviado com nota fiscal e prazo de garantia de 2 anos, exigido pela ata da assembleia.'],
                        [-25, InteractionType::WhatsApp, 'in', 'Márcia: aprovado em assembleia! Pode agendar a instalação pro salão de festas e a portaria.'],
                        [-10, InteractionType::Meeting, null, 'Instalação realizada no salão de festas e na portaria, conforme especificado na ata.'],
                        [-9, InteractionType::WhatsApp, 'in', 'Ficou ótimo! Vou indicar vocês pro condomínio vizinho, a administradora é a mesma.'],
                    ],
                ],
                [
                    'name' => 'Rafael Bittencourt',
                    'email' => 'rafael.bittencourt@example.com',
                    'whatsapp_number' => '5520970040005',
                    'assigned' => 'ricardo',
                    'source' => CustomerSource::Import,
                    'notes' => 'Importado de planilha de feira de decoração. Ainda sem contato efetivo.',
                    'deals' => [
                        'main' => [
                            'title' => 'Persianas — contato de feira',
                            'status' => DealStatus::Open,
                            'opened_at' => -5,
                        ],
                    ],
                    'timeline' => [
                        [-5, InteractionType::Note, null, 'Contato coletado no estande da feira Casa Cor. Ligar para qualificar interesse.'],
                    ],
                ],
                [
                    'name' => 'Hotel Pousada Vale Verde (gerente Tereza Sá)',
                    'email' => 'tereza@pousadavaleverde.example',
                    'whatsapp_number' => '5520970040006',
                    'assigned' => 'sabrina',
                    'source' => CustomerSource::WhatsApp,
                    'notes' => 'Pousada pequena. Projeto de 18 quartos parado por atraso na importação do tecido escolhido.',
                    'deals' => [
                        // Override of the general Inactive→Won pattern: the
                        // supply problem left the outcome genuinely
                        // undecided (accept a substitute fabric or not) —
                        // unlike a paused-delivery Won deal, this one never
                        // reached a firm, unconditional "yes".
                        'main' => [
                            'title' => 'Persianas blackout — 18 quartos',
                            'status' => DealStatus::Open,
                            'opened_at' => -60,
                            'notes' => 'Pedido feito, mas o fornecedor do tecido importado atrasou; decidindo se aceita um tecido substituto.',
                        ],
                    ],
                    'timeline' => [
                        [-60, InteractionType::Meeting, null, 'Visita técnica aos 18 quartos e áreas comuns da pousada.'],
                        [-50, InteractionType::WhatsApp, 'out', 'Tereza, orçamento fechado para os 18 quartos com o tecido blackout importado que vocês escolheram.'],
                        [-50, InteractionType::WhatsApp, 'in', 'Perfeito, pode seguir com o pedido.'],
                        [-15, InteractionType::WhatsApp, 'out', 'Tereza, preciso te avisar: o fornecedor do tecido importado atrasou o desembaraço aduaneiro, nosso prazo vai estourar em pelo menos 3 semanas.'],
                        [-15, InteractionType::WhatsApp, 'in', 'Isso complica, tenho reserva de grupo pro mês que vem. Não dá pra usar outro tecido similar nesses quartos?'],
                        [-14, InteractionType::Note, null, 'Proposto tecido nacional equivalente para os quartos com reserva mais próxima. Aguardando decisão da gerente.'],
                    ],
                ],
            ],
        ];
    }

    private function interiorArchitectureNiche(): array
    {
        return [
            'organization' => 'Traço Estúdio de Interiores',
            'salespeople' => [
                'larissa' => ['name' => 'Larissa Homem de Mello', 'email' => 'larissa@tracoestudio.example'],
                'gabriel' => ['name' => 'Gabriel Story', 'email' => 'gabriel@tracoestudio.example'],
            ],
            'customers' => [
                [
                    'name' => 'Camila e Rodrigo Pessanha',
                    'email' => 'camila.pessanha@example.com',
                    'whatsapp_number' => '5520970050001',
                    'assigned' => 'larissa',
                    'source' => CustomerSource::LinkedIn,
                    'notes' => 'Casal reformando apartamento de 90m². Projeto completo aprovado, em execução.',
                    'deals' => [
                        'main' => [
                            'title' => 'Reforma apartamento 90m²',
                            'status' => DealStatus::Won,
                            'opened_at' => -80,
                            'closed_at' => -30,
                        ],
                        'home_office' => [
                            'title' => 'Cantinho home office',
                            'status' => DealStatus::Open,
                            'opened_at' => -1,
                            // Same rep does the upsell here, unlike the
                            // Rogério/André/Marcos cases — both flavors are
                            // represented across the five multi-deal customers.
                        ],
                    ],
                    'timeline' => [
                        [-80, InteractionType::Meeting, null, 'Briefing inicial: casal quer estilo aconchegante, orçamento de R$ 45.000 para mobiliário e reforma leve.'],
                        [-65, InteractionType::Meeting, null, 'Apresentação do moodboard e dos primeiros renders 3D da sala e cozinha.'],
                        [-64, InteractionType::WhatsApp, 'in', 'Amamos o render da sala! Só achamos o sofá meio grande pro espaço, dá pra ajustar?'],
                        [-64, InteractionType::WhatsApp, 'out', 'Consigo sim, vou trazer duas opções de sofá menores mantendo a mesma paleta de cores.'],
                        [-30, InteractionType::Email, null, 'Projeto executivo final aprovado e enviado para os fornecedores de marcenaria.'],
                        [-5, InteractionType::WhatsApp, 'in', 'A marcenaria falou que o prazo da bancada vai atrasar 2 semanas. Isso afeta a instalação do restante?'],
                        [-5, InteractionType::WhatsApp, 'out', 'Vou reorganizar o cronograma pra instalar primeiro os móveis soltos e deixar a bancada por último, assim não trava o resto da obra.'],
                        [-1, InteractionType::WhatsApp, 'in', 'Vendo o quarto de hóspedes vazio, será que dá pra criar um cantinho de home office ali? Separado do que já combinamos.', 'home_office'],
                        [-1, InteractionType::WhatsApp, 'out', 'Dá sim! Consigo aproveitar o mesmo marceneiro. Te mando uma proposta à parte, sem mexer no cronograma da reforma principal.', 'home_office'],
                    ],
                ],
                [
                    'name' => 'Bruna Salviano',
                    'email' => 'bruna@salvianoadv.example',
                    'whatsapp_number' => '5520970050002',
                    'assigned' => 'gabriel',
                    'source' => CustomerSource::WhatsApp,
                    'notes' => 'Reforma de escritório de advocacia pequeno, 4 salas. Comparando com outro escritório de design.',
                    'deals' => [
                        'main' => [
                            'title' => 'Reforma de escritório de advocacia (4 salas)',
                            'status' => DealStatus::Open,
                            'opened_at' => -18,
                            'notes' => 'Comparando com proposta de outro escritório de design.',
                        ],
                    ],
                    'timeline' => [
                        [-18, InteractionType::WhatsApp, 'in', 'Oi, vi o projeto de vocês no Instagram, é bem parecido com o que eu imagino pro escritório. Fazem projeto comercial também?'],
                        [-18, InteractionType::WhatsApp, 'out', 'Fazemos sim! Você tem uma ideia de orçamento e prazo em mente pra gente já alinhar a proposta certa?'],
                        [-15, InteractionType::Meeting, null, 'Visita ao escritório atual: 4 salas, recepção pequena, precisa otimizar espaço de arquivo físico.'],
                        [-6, InteractionType::WhatsApp, 'in', 'Recebi a proposta de vocês e de outro escritório. O valor de vocês está uns 20% acima. O que justifica?'],
                        [-6, InteractionType::WhatsApp, 'out', 'Entendo a comparação. No nosso projeto entra acompanhamento semanal de obra incluso, não só o projeto — costuma evitar retrabalho que sai caro depois. Posso te mostrar um caso assim?'],
                    ],
                ],
                [
                    'name' => 'Loja Alma Boutique (sócia Denise Farah)',
                    'email' => 'denise@almaboutique.example',
                    'whatsapp_number' => '5520970050003',
                    'assigned' => 'larissa',
                    'source' => CustomerSource::Manual,
                    'notes' => 'Projeto de interior comercial para loja de roupas em shopping. Prazo apertado por causa da inauguração.',
                    'deals' => [
                        'main' => [
                            'title' => 'Projeto interior — nova loja no shopping',
                            'status' => DealStatus::Won,
                            'opened_at' => -40,
                            'closed_at' => -20,
                        ],
                    ],
                    'timeline' => [
                        [-40, InteractionType::Meeting, null, 'Briefing: nova loja no shopping, inauguração marcada para a Black Friday, prazo curto de 6 semanas.'],
                        [-38, InteractionType::Email, null, 'Conceito visual e paleta enviados no mesmo dia por causa do prazo apertado.'],
                        [-20, InteractionType::WhatsApp, 'in', 'Denise: o shopping aprovou o projeto de vitrine sem ressalvas, podemos seguir.'],
                        [-10, InteractionType::Meeting, null, 'Acompanhamento de obra: montagem das araras e do balcão de caixa dentro do prazo.'],
                        [-2, InteractionType::WhatsApp, 'out', 'Denise, confirmando: entrega final e ajustes finos na quarta, dois dias antes da inauguração.'],
                    ],
                ],
                [
                    'name' => 'Espaço Jardim dos Ipês (noivos Letícia e Bruno Katsuragi)',
                    'email' => 'leticia.katsuragi@example.com',
                    'whatsapp_number' => '5520970050004',
                    'assigned' => 'gabriel',
                    'source' => CustomerSource::Other,
                    'notes' => 'Projeto de decoração de casamento. Cancelaram por reduzir o orçamento geral do evento.',
                    'deals' => [
                        'main' => [
                            'title' => 'Decoração de casamento',
                            'status' => DealStatus::Lost,
                            'opened_at' => -50,
                            'closed_at' => -29,
                            'notes' => 'Proposta enviada, mas o casal fechou com outra assessoria — nunca chegou a ser assinado.',
                        ],
                    ],
                    'timeline' => [
                        [-50, InteractionType::Meeting, null, 'Reunião de briefing: decoração completa para casamento de 150 convidados, estilo boho.'],
                        [-45, InteractionType::Email, null, 'Proposta e moodboard enviados, orçamento de R$ 22.000.'],
                        [-30, InteractionType::WhatsApp, 'in', 'A gente precisou cortar o orçamento geral da festa e a decoração ficou cara demais pro que sobrou. Vamos ter que cancelar com vocês.'],
                        [-30, InteractionType::WhatsApp, 'out', 'Entendo, casamento tem muita conta mesmo. Se quiser, posso te mandar uma versão enxuta, só com o essencial, antes de vocês decidirem de vez.'],
                        [-29, InteractionType::WhatsApp, 'in', 'Já fechamos com a assessoria de outro jeito, mas obrigada pela atenção.'],
                        [-29, InteractionType::Note, null, 'Cancelado por corte de orçamento do evento, não por insatisfação com o projeto.'],
                    ],
                ],
                [
                    'name' => 'Fernando e Beatriz Quintanilha',
                    'email' => 'fernando.quintanilha@example.com',
                    'whatsapp_number' => '5520970050005',
                    'assigned' => 'larissa',
                    'source' => CustomerSource::Import,
                    'notes' => 'Casal quer ampliar a casa (puxadinho de suíte). Contato importado de planilha de indicações antigas.',
                    'deals' => [
                        'main' => [
                            'title' => 'Ampliação — suíte nova',
                            'status' => DealStatus::Open,
                            'opened_at' => -6,
                        ],
                    ],
                    'timeline' => [
                        [-6, InteractionType::Note, null, 'Indicação antiga de uma cliente satisfeita. Ligar para entender o escopo da ampliação.'],
                        [-2, InteractionType::Call, null, 'Primeira call: querem ampliar a casa com uma suíte nova, ainda sem projeto arquitetônico aprovado na prefeitura.'],
                    ],
                ],
                [
                    'name' => 'Consultório Dra. Helena Miranda',
                    'email' => 'helena@drahelenamiranda.example',
                    'whatsapp_number' => '5520970050006',
                    'assigned' => 'gabriel',
                    'source' => CustomerSource::WhatsApp,
                    'notes' => 'Consultório de psicologia. Projeto pausado enquanto ela decide se muda de endereço.',
                    'deals' => [
                        // Override, same reasoning as Hotel Pousada Vale
                        // Verde: only a conceptual project was ever sent,
                        // never approved or paid for — no "already bought"
                        // moment, so this stays Open rather than Won.
                        'main' => [
                            'title' => 'Reforma consultório — acústica e iluminação',
                            'status' => DealStatus::Open,
                            'opened_at' => -70,
                            'notes' => 'Projeto conceitual enviado; cliente ainda decidindo se muda de prédio.',
                        ],
                    ],
                    'timeline' => [
                        [-70, InteractionType::WhatsApp, 'in', 'Oi, preciso reformar meu consultório, quero um ambiente mais acolhedor pros pacientes.'],
                        [-68, InteractionType::Meeting, null, 'Visita ao consultório atual: 28m², iluminação ruim, sem isolamento acústico entre as salas.'],
                        [-55, InteractionType::Email, null, 'Projeto conceitual enviado com foco em acústica e iluminação indireta.'],
                        [-20, InteractionType::WhatsApp, 'in', 'Helena: surgiu a possibilidade de eu mudar de prédio ano que vem. Vou segurar a reforma até decidir, não faz sentido investir aqui se eu for sair.'],
                        [-20, InteractionType::Note, null, 'Projeto pausado até a cliente decidir sobre a mudança de endereço. Retomar contato em 2-3 meses.'],
                    ],
                ],
            ],
        ];
    }
}
