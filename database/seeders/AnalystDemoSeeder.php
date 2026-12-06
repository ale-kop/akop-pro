<?php

namespace Database\Seeders;

use App\Actions\Organizations\CreateOrganization;
use App\Enums\CustomerSource;
use App\Enums\DealValueSource;
use App\Enums\InteractionType;
use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\DealStage;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Demo account for Meta's App Review analyst.
 *
 * It runs in production, so no factories: the deploy uses
 * `composer install --no-dev` and Faker — where the factories take their data
 * from — simply does not exist there. Everything here is literal.
 *
 *     php artisan db:seed --class=AnalystDemoSeeder
 *
 * Idempotent: running it again duplicates nothing and does not touch the
 * password of someone who already exists. The password is only generated and
 * printed on creation.
 *
 * Do not use `WithoutModelEvents` here: it is BelongsToOrganization's `creating`
 * event that stamps `organization_id`, and without it RLS refuses every
 * INSERT.
 */
class AnalystDemoSeeder extends Seeder
{
    private const ORGANIZATION = 'AKOP Pro — Demo';

    private const ANALYST_EMAIL = 'analista@example.com';

    public function run(): void
    {
        $organization = $this->organization();

        Tenancy::use($organization);

        $analyst = $this->analyst($organization);

        // The customer list shows the owner on every row: with a single
        // salesperson the column becomes repetition and the screen looks fake.
        $owners = [
            'analyst' => $analyst->id,
            'rafael' => $this->salesperson('Rafael Antunes', 'rafael.antunes@example.com')->id,
            'beatriz' => $this->salesperson('Beatriz Camargo', 'beatriz.camargo@example.com')->id,
        ];

        $companies = $this->companies();

        foreach ($this->customers() as $data) {
            $customer = Customer::firstOrCreate(
                ['whatsapp_number' => $data['whatsapp_number']],
                [
                    'company_id' => $companies[$data['company']] ?? null,
                    'assigned_to' => $owners[$data['assigned']],
                    'created_by' => $analyst->id,
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'phone' => $data['whatsapp_number'],
                    'source' => $data['source'],
                    'notes' => $data['notes'],
                ],
            );

            $this->timeline($customer, $data['timeline'], $analyst->id);
            $this->deal($customer, $data['deal'] ?? null);
        }

        $this->command?->info('Organização: '.$organization->name);
        $this->command?->info('Analista: '.self::ANALYST_EMAIL);
    }

    /**
     * The organization is the tenant itself, and `organizations` is under RLS —
     * what knows how to create that row is the sign-up action, not a loose
     * create.
     */
    private function organization(): Organization
    {
        $id = $this->existingOrganizationId();

        if (! $id) {
            return app(CreateOrganization::class)->handle(self::ORGANIZATION);
        }

        // Enter the tenant before reading: the row exists, but the policy only
        // returns it once app.organization_id points at it.
        Tenancy::useId($id);

        return Organization::findOrFail($id);
    }

    /**
     * Looking for the organization from outside any tenant is the case where
     * `withoutGlobalScopes()` misleads: it removes Eloquent's scope and leaves
     * RLS standing, so the lookup comes back empty even with the row right there
     * — and the seeder would create a new organization on every run.
     *
     * The read goes through the migrations connection, which owns the tables and
     * is therefore exempt from the policy. It is the same connection the deploy
     * already uses, and a seeder is an operations tool just like a migration.
     */
    private function existingOrganizationId(): ?int
    {
        $connection = DB::connection()->getDriverName() === 'pgsql'
            ? DB::connection('pgsql_migrations')
            : DB::connection();

        return $connection->table('organizations')
            ->where('name', self::ORGANIZATION)
            ->orderBy('id')
            ->value('id');
    }

    private function analyst(Organization $organization): User
    {
        // `users.email` is unique across the whole database, but the lookup
        // only sees the current tenant. Without this check, an e-mail that exists
        // in another organization — or orphaned, because users.organization_id is
        // nullOnDelete and survives its deletion — would surface as a raw
        // unique-violation error, without saying what happened.
        $owner = $this->organizationIdOfUser(self::ANALYST_EMAIL);

        if ($owner !== null && $owner !== $organization->id) {
            throw new RuntimeException(
                'O e-mail '.self::ANALYST_EMAIL.' já pertence a outra organização'
                .' (organization_id: '.($owner ?: 'nenhuma').'). Remova esse usuário'
                .' ou use outro e-mail antes de semear.'
            );
        }

        $user = User::firstWhere('email', self::ANALYST_EMAIL);

        if ($user) {
            $this->command?->warn('O analista já existe — senha preservada.');

            return $user;
        }

        // Generated and shown exactly once: a password fixed in the repository
        // becomes a valid production credential for anyone with code access.
        $password = Str::password(16, symbols: false);

        $user = User::create([
            'role' => UserRole::Admin,
            'name' => 'Analista Meta',
            'email' => self::ANALYST_EMAIL,
            'password' => $password,
        ]);

        $this->command?->newLine();
        $this->command?->info('Senha do analista: '.$password);
        $this->command?->warn('Anote agora — ela não é exibida de novo.');
        $this->command?->newLine();

        return $user;
    }

    /**
     * Which organization an e-mail belongs to, looking at the whole database.
     *
     * Returns `null` when the e-mail is free and `0` when the user exists with
     * no organization — the two cases have to be distinguishable, because the
     * second one blocks creation just the same.
     */
    private function organizationIdOfUser(string $email): ?int
    {
        $connection = DB::connection()->getDriverName() === 'pgsql'
            ? DB::connection('pgsql_migrations')
            : DB::connection();

        $row = $connection->table('users')->where('email', $email)->first(['organization_id']);

        return $row ? (int) $row->organization_id : null;
    }

    /**
     * The team's salespeople — they exist so customer and WhatsApp number
     * assignment has something to show. Password generated and discarded: nobody
     * needs to log in as them.
     */
    private function salesperson(string $name, string $email): User
    {
        return User::firstOrCreate(
            ['email' => $email],
            [
                'role' => UserRole::Salesperson,
                'name' => $name,
                'password' => Str::password(16, symbols: false),
            ],
        );
    }

    /**
     * @return array<string, int>
     */
    private function companies(): array
    {
        $names = [
            'Móveis Bertoni' => '12.345.678/0001-90',
            'Clínica Vitalis' => '98.765.432/0001-10',
            'Construtora Aracê' => '45.678.912/0001-33',
            'Padaria Sant\'Anna' => '23.456.789/0001-55',
            'Auto Center Piracema' => '34.567.891/0001-72',
        ];

        $companies = [];

        foreach ($names as $name => $cnpj) {
            $companies[$name] = Company::firstOrCreate(['name' => $name], ['cnpj' => $cnpj])->id;
        }

        return $companies;
    }

    /**
     * A small, plausible dataset: varied stages, varied sources and
     * conversations that read like conversations. An empty screen — or one filled
     * with "Lorem ipsum" — reads as a prototype, and "the app seems to exist only
     * for the review" is a recurring reason for rejection.
     *
     * @return array<int, array<string, mixed>>
     */
    private function customers(): array
    {
        return [
            [
                'name' => 'Mariana Duarte',
                'email' => 'mariana.duarte@moveisbertoni.example',
                'whatsapp_number' => '5520987770001',
                'deal' => ['title' => 'Reposição — 40 unidades modelo azul', 'stage' => 'Sucesso', 'value' => 18400],
                'company' => 'Móveis Bertoni',
                'assigned' => 'analyst',
                'source' => CustomerSource::WhatsApp,
                'notes' => 'Compra recorrente para as lojas da região de Londrina. Prefere ser chamada no WhatsApp pela manhã.',
                'timeline' => [
                    [-18, InteractionType::WhatsApp, 'in', 'Bom dia! Vocês têm o modelo azul em estoque?'],
                    [-18, InteractionType::WhatsApp, 'out', 'Bom dia, Mariana! Tenho sim, passo as fotos agora.'],
                    [-17, InteractionType::Call, null, 'Ligação de 12 minutos alinhando prazo de entrega das 40 unidades.'],
                    [-3, InteractionType::WhatsApp, 'out', 'O pedido saiu hoje, previsão de chegar quinta.'],
                ],
            ],
            [
                'name' => 'Paulo Rezende',
                'email' => 'paulo@clinicavitalis.example',
                'whatsapp_number' => '5520987770002',
                'deal' => ['title' => 'Integração com o agendamento', 'stage' => 'Negociando'],
                'company' => 'Clínica Vitalis',
                'assigned' => 'rafael',
                'source' => CustomerSource::WhatsApp,
                'notes' => 'Avaliando trocar o sistema atual. Decisão passa pela sócia.',
                'timeline' => [
                    [-9, InteractionType::WhatsApp, 'in', 'Oi, vi o site de vocês. Dá para integrar com o nosso agendamento?'],
                    [-9, InteractionType::WhatsApp, 'out', 'Oi, Paulo! Dá sim. Posso te mostrar numa call de 20 minutos?'],
                    [-7, InteractionType::Meeting, null, 'Demonstração feita. Pediu proposta com dois cenários de licença.'],
                ],
            ],
            [
                'name' => 'Juliana Prado',
                'email' => 'juliana.prado@arace.example',
                'whatsapp_number' => '5520987770003',
                'deal' => ['title' => 'Plano anual — 3 licenças', 'stage' => 'Proposta enviada', 'value' => 9600],
                'company' => 'Construtora Aracê',
                'assigned' => 'analyst',
                'source' => CustomerSource::LinkedIn,
                'notes' => 'Chegou por indicação. Ainda não respondeu ao primeiro contato.',
                'timeline' => [
                    [-5, InteractionType::LinkedIn, null, 'Mensagem de apresentação enviada pelo LinkedIn.'],
                    [-2, InteractionType::Note, null, 'Sem resposta até agora. Tentar por telefone na semana que vem.'],
                ],
            ],
            [
                'name' => 'Eduardo Vasques',
                'email' => 'eduardo.vasques@example.com',
                'whatsapp_number' => '5520987770004',
                'deal' => ['title' => 'Troca do sistema atual', 'stage' => 'Interesse'],
                'company' => null,
                'assigned' => 'rafael',
                'source' => CustomerSource::WhatsApp,
                'notes' => 'Cliente pequeno, compra direto pelo WhatsApp sem cotação formal.',
                'timeline' => [
                    [-12, InteractionType::WhatsApp, 'in', 'Fala! Consegue me mandar o orçamento daquele item?'],
                    [-12, InteractionType::WhatsApp, 'out', 'Claro, te mando ainda hoje.'],
                    [-11, InteractionType::WhatsApp, 'in', 'Fechado, pode faturar.'],
                ],
            ],
            [
                'name' => 'Carla Ishikawa',
                'email' => 'carla@clinicavitalis.example',
                'whatsapp_number' => '5520987770005',
                'deal' => ['title' => 'Contrato de manutenção', 'stage' => 'Contrato', 'value' => 24000],
                'company' => 'Clínica Vitalis',
                'assigned' => 'analyst',
                'source' => CustomerSource::Manual,
                'notes' => 'Sócia do Paulo. Participou da demonstração, não retornou depois.',
                'timeline' => [
                    [-7, InteractionType::Meeting, null, 'Participou da demonstração junto com o Paulo.'],
                    [-1, InteractionType::Note, null, 'Retomar quando a proposta for aprovada pelo sócio.'],
                ],
            ],
            [
                'name' => 'Ricardo Nobrega',
                'email' => 'ricardo.nobrega@moveisbertoni.example',
                'whatsapp_number' => '5520987770006',
                'deal' => ['title' => 'Pedido especial — vitrine', 'stage' => 'Não concretizado'],
                'company' => 'Móveis Bertoni',
                'assigned' => 'rafael',
                'source' => CustomerSource::Import,
                'notes' => 'Comprador da unidade de Valinhos. Importado da planilha antiga.',
                'timeline' => [
                    [-20, InteractionType::Email, null, 'Enviada apresentação institucional.'],
                    [-6, InteractionType::Call, null, 'Ligação rápida: pediu para retomar depois do balanço.'],
                ],
            ],
            [
                'name' => 'Fernanda Beltrão',
                'email' => 'fernanda@santanna.example',
                'whatsapp_number' => '5520987770007',
                'deal' => ['title' => 'Expansão para a segunda unidade', 'stage' => 'Negociando', 'value' => 31000],
                'company' => "Padaria Sant'Anna",
                'assigned' => 'beatriz',
                'source' => CustomerSource::WhatsApp,
                'notes' => 'Pedido semanal fixo, sempre às segundas. Avisa por áudio quando quer mudar a quantidade.',
                'timeline' => [
                    [-28, InteractionType::WhatsApp, 'in', 'Oi! Vocês entregam na região do Cambuí?'],
                    [-28, InteractionType::WhatsApp, 'out', 'Entregamos sim, Fernanda. Segunda e quinta pela manhã.'],
                    [-21, InteractionType::WhatsApp, 'in', 'Perfeito, quero começar semana que vem.'],
                    [-14, InteractionType::WhatsApp, 'out', 'Pedido confirmado para segunda, 7h.'],
                    [-4, InteractionType::WhatsApp, 'in', '[áudio]'],
                    [-4, InteractionType::Note, null, 'Pediu para dobrar a quantidade nas próximas duas semanas.'],
                ],
            ],
            [
                'name' => 'Marcos Aurélio Pinto',
                'email' => 'marcos@autocenterpiracema.example',
                'whatsapp_number' => '5520987770008',
                'deal' => ['title' => 'Piloto de 30 dias', 'stage' => 'Interesse'],
                'company' => 'Auto Center Piracema',
                'assigned' => 'analyst',
                'source' => CustomerSource::LinkedIn,
                'notes' => 'Veio pelo LinkedIn. Responde melhor à noite.',
                'timeline' => [
                    [-10, InteractionType::LinkedIn, null, 'Primeiro contato pelo LinkedIn.'],
                    [-8, InteractionType::WhatsApp, 'out', 'Boa noite, Marcos! Vi que vocês estão expandindo a oficina.'],
                    [-8, InteractionType::WhatsApp, 'in', 'Boa noite. Estamos sim, me manda mais detalhes.'],
                ],
            ],
            [
                'name' => 'Simone Vasconcelos',
                'email' => 'simone.v@arace.example',
                'whatsapp_number' => '5520987770009',
                'company' => 'Construtora Aracê',
                'assigned' => 'beatriz',
                'source' => CustomerSource::Manual,
                'notes' => 'Responsável por compras. Prefere tudo formalizado por e-mail depois do combinado no WhatsApp.',
                'timeline' => [
                    [-35, InteractionType::Meeting, null, 'Reunião de abertura de conta na obra do Swiss Park.'],
                    [-30, InteractionType::Email, null, 'Contrato assinado e enviado para o jurídico.'],
                    [-15, InteractionType::WhatsApp, 'in', 'Preciso adiantar a entrega da segunda etapa, dá?'],
                    [-15, InteractionType::WhatsApp, 'out', 'Consigo antecipar em três dias. Formalizo por e-mail.'],
                    [-15, InteractionType::Email, null, 'Antecipação da segunda etapa confirmada por escrito.'],
                ],
            ],
            [
                'name' => 'Thiago Menezes',
                'email' => 'thiago.menezes@example.com',
                'whatsapp_number' => '5520987770010',
                'company' => null,
                'assigned' => 'rafael',
                'source' => CustomerSource::WhatsApp,
                'notes' => 'Chegou pelo anúncio. Ainda não qualificado.',
                'timeline' => [
                    [-2, InteractionType::WhatsApp, 'in', 'Vi o anúncio de vocês, como funciona?'],
                    [-2, InteractionType::WhatsApp, 'out', 'Oi, Thiago! Te explico rapidinho. Você atende clientes pelo WhatsApp hoje?'],
                ],
            ],
            [
                'name' => 'Luciana Ferraz',
                'email' => 'luciana@clinicavitalis.example',
                'whatsapp_number' => '5520987770011',
                'company' => 'Clínica Vitalis',
                'assigned' => 'analyst',
                'source' => CustomerSource::Other,
                'notes' => 'Cancelou por corte de orçamento. Pediu para ser procurada no próximo semestre.',
                'timeline' => [
                    [-90, InteractionType::Meeting, null, 'Implantação concluída com a equipe da recepção.'],
                    [-45, InteractionType::Call, null, 'Reclamou da adesão baixa entre os atendentes.'],
                    [-30, InteractionType::WhatsApp, 'in', 'Infelizmente vamos precisar cancelar por enquanto.'],
                    [-30, InteractionType::Note, null, 'Cancelamento por corte de orçamento. Retomar em janeiro.'],
                ],
            ],
            [
                'name' => 'Bruno Sakamoto',
                'email' => 'bruno@santanna.example',
                'whatsapp_number' => '5520987770012',
                'company' => "Padaria Sant'Anna",
                'assigned' => 'beatriz',
                'source' => CustomerSource::Import,
                'notes' => 'Sócio da Fernanda. Não participa das compras do dia a dia.',
                'timeline' => [
                    [-60, InteractionType::Email, null, 'Incluído como contato secundário na conta.'],
                ],
            ],
            [
                'name' => 'Patrícia Lemes',
                'email' => 'patricia.lemes@example.com',
                'whatsapp_number' => '5520987770013',
                'company' => null,
                'assigned' => 'rafael',
                'source' => CustomerSource::WhatsApp,
                'notes' => 'Revende para lojas menores. Volume baixo, frequência alta.',
                'timeline' => [
                    [-40, InteractionType::WhatsApp, 'in', 'Bom dia, vocês vendem para revenda?'],
                    [-40, InteractionType::WhatsApp, 'out', 'Vendemos! A partir de 10 peças já vale a tabela de revenda.'],
                    [-25, InteractionType::WhatsApp, 'in', 'Fecha 15 então.'],
                    [-9, InteractionType::WhatsApp, 'in', 'Consegue repetir o mesmo pedido?'],
                    [-9, InteractionType::WhatsApp, 'out', 'Repetido e faturado, Patrícia.'],
                ],
            ],
            [
                'name' => 'Gustavo Terra',
                'email' => 'gustavo.terra@autocenterpiracema.example',
                'whatsapp_number' => '5520987770014',
                'company' => 'Auto Center Piracema',
                'assigned' => 'analyst',
                'source' => CustomerSource::Manual,
                'notes' => 'Indicado pelo Marcos. Ainda sem contato.',
                'timeline' => [
                    [-1, InteractionType::Note, null, 'Indicação do Marcos. Ligar na quinta.'],
                ],
            ],
        ];
    }

    /**
     * The negotiation this customer is in, if any.
     *
     * Not every contact has one, and that is the realistic part: a demo base
     * where every single person is mid-purchase reads as fabricated, which is
     * the exact failure App Review calls "seems to exist only for the review".
     * The ones that do have a deal are spread across the ladder, because the
     * customer list and the board both show the step now that a person no
     * longer carries one.
     *
     * @param  array{title: string, stage: string, value?: int}|null  $definition
     */
    private function deal(Customer $customer, ?array $definition): void
    {
        if (! $definition || $customer->deals()->exists()) {
            return;
        }

        $stage = DealStage::where('name', $definition['stage'])->sole();

        $deal = Deal::start($customer, ['title' => $definition['title']], $stage->status);
        $deal->moveTo($stage);

        if (isset($definition['value'])) {
            $deal->priceAt($definition['value'] * 100, DealValueSource::Informed);
        }
    }

    /**
     * @param  array<int, array{0: int, 1: InteractionType, 2: ?string, 3: string}>  $entries
     */
    private function timeline(Customer $customer, array $entries, int $userId): void
    {
        foreach ($entries as [$daysAgo, $type, $direction, $content]) {
            Interaction::firstOrCreate(
                [
                    'customer_id' => $customer->id,
                    'content' => $content,
                ],
                [
                    'user_id' => $userId,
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
}
