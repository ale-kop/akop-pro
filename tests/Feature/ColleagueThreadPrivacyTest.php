<?php

namespace Tests\Feature;

use App\Actions\Assistant\ResolveCustomer;
use App\Ai\TunedAgent;
use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Enums\CustomerKind;
use App\Enums\InteractionType;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Services\DashboardOverviewService;
use App\Support\Tenancy;
use App\View\Components\Whatsapp\MessageLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DrivesTheAssistant;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Only the two people in a colleague conversation see it, and each sees only
 * their own side: the owner sees the thread, and the colleague in it, another
 * seller, the administrator and a support visit do not (README,
 * "Colleague conversations", decision 1 and "Privacy").
 */
class ColleagueThreadPrivacyTest extends TestCase
{
    use DrivesTheAssistant, RefreshesTenantDatabase;

    private const TODAY = '2026-09-03 10:00:00';

    private Organization $organization;

    /** @var array<string, User> */
    private array $people;

    private Customer $thread;

    private Interaction $message;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::TODAY));
        Storage::fake('media');
        config(['akop.superadmin_domains' => ['akop.pro']]);

        $this->organization = Organization::factory()->create();
        Tenancy::useId($this->organization->id);

        foreach (['owner' => 'Ana Souza', 'colleague' => 'Pedro Lima', 'seller' => 'Carla Dias', 'admin' => 'Bia Rocha'] as $role => $name) {
            $this->people[$role] = User::factory()->create([
                'organization_id' => $this->organization->id,
                'name' => $name,
                'role' => $role === 'admin' ? 'admin' : 'salesperson',
            ]);
        }

        $this->thread = Customer::withoutGlobalScope(Customer::THREADS_SCOPE)->create([
            'kind' => CustomerKind::Colleague,
            'assigned_to' => $this->people['owner']->id,
            'created_by' => $this->people['owner']->id,
            'colleague_user_id' => $this->people['colleague']->id,
            'name' => 'Pedro Lima',
            'whatsapp_number' => '5520987650002',
        ]);
        $this->message = $this->thread->interactions()->create([
            'user_id' => $this->people['owner']->id,
            'type' => InteractionType::WhatsApp,
            'content' => 'Segredo do Pedro',
            'occurred_at' => now()->subHour(),
            'metadata' => ['direction' => 'in', 'type' => 'text', 'wa_message_id' => 'wamid.THREAD'],
        ]);
        $this->message->addMedia(UploadedFile::fake()->image('foto.png'))->toMediaCollection(Interaction::ATTACHMENTS);
        $this->entry($this->thread, 'Tarefa do Pedro');

        // A customer of the owner's, so a board that came back empty proves nothing.
        $marcos = Customer::create(['name' => 'Marcos Silva', 'assigned_to' => $this->people['owner']->id]);
        $this->entry($marcos, 'Tarefa do Marcos');
    }

    // --------------------------------------------------------- the owner

    public function test_the_owner_sees_the_thread_apart_from_the_customers_with_its_badge(): void
    {
        $this->actingAs($this->people['owner']);

        $list = $this->get(route('customers.index'))->assertOk();
        $list->assertSeeInOrder(['Marcos Silva', 'Colegas', 'Pedro Lima', 'Colega']);
        // The thread's row draws its own preview and never asks for the
        // customer's, which is contact and deals; choosing it opens what its
        // page shows, in the panel.
        $list->assertDontSee(route('customers.preview', $this->thread));
        $list->assertSee(route('customers.panel', $this->thread));

        $panel = $this->getJson(route('customers.panel', $this->thread))->assertOk()->json('content');
        $this->assertStringContainsString('Tarefa do Pedro', $panel);
        $this->assertStringContainsString('Só você vê', $panel);
        $this->assertStringNotContainsString('O que fazer', $panel);
        $this->assertStringNotContainsString('Negócios', $panel);

        $this->get(route('customers.show', $this->thread))->customerPanel()
            ->assertOk()
            ->assertSee('Segredo do Pedro')
            ->assertSee('Tarefa do Pedro')
            ->assertSee('Só você vê')
            ->assertDontSee('O que fazer')
            ->assertDontSee('Quem é')
            ->assertDontSee('Negócios');

        $this->get(route('media.show', ['media' => $this->message->attachment()]))->assertOk();
    }

    /** "Minhas" constrains the customer's owner, which a thread's is. */
    public function test_the_owners_calendar_and_dashboard_carry_the_threads_entry_by_name(): void
    {
        $this->actingAs($this->people['owner']);

        $this->get(route('calendar.index'))
            ->assertOk()
            ->assertSee('Tarefa do Pedro')
            ->assertSee(route('customers.show', $this->thread));

        $today = app(DashboardOverviewService::class)->todayAgenda($this->people['owner']);
        $this->assertSame('Pedro Lima', $today->firstWhere('title', 'Tarefa do Pedro')->customer->name);
    }

    // -------------------------------------------------------- the others

    public static function others(): array
    {
        return [
            'the colleague in it' => ['colleague'],
            'another seller' => ['seller'],
            'the administrator' => ['admin'],
        ];
    }

    #[DataProvider('others')]
    public function test_nobody_else_reaches_the_thread(string $viewer): void
    {
        $this->actingAs($this->people[$viewer]);

        $this->get(route('customers.show', $this->thread))->assertNotFound();
        $this->getJson(route('customers.panel', $this->thread))->assertNotFound();

        $this->get(route('customers.index'))
            ->assertOk()
            ->assertSee('Marcos Silva')
            ->assertDontSee('Colegas')
            ->assertDontSee('Segredo do Pedro');

        $this->get(route('media.show', ['media' => $this->message->attachment()]))->assertForbidden();

        // The team's board: everybody's customers, and nobody's thread.
        $this->get(route('calendar.index', ['filter' => ['scope' => 'team']]))
            ->assertOk()
            ->assertSee('Tarefa do Marcos')
            ->assertDontSee('Tarefa do Pedro')
            ->assertDontSee(route('customers.show', $this->thread));

        $this->assertNull(MessageLog::query()->firstWhere('id', $this->message->id));
    }

    /**
     * A column-constrained load leaves `kind` out, which production reads as
     * null — a customer, visible to everybody. The check asks the database.
     */
    public function test_a_thread_loaded_without_its_kind_is_still_a_thread(): void
    {
        $partial = Customer::withoutGlobalScope(Customer::THREADS_SCOPE)->select(['id', 'organization_id', 'assigned_to'])->find($this->thread->id);

        $this->assertFalse($this->people['seller']->can('view', $partial));
        $this->assertTrue($partial->isColleagueThread());
        $this->assertFalse($partial->isDirty());
    }

    /** Only a row read back without its kind asks the database; one just made already knows. */
    public function test_a_customer_just_created_knows_its_kind_without_asking(): void
    {
        $customer = Customer::create(['name' => 'Joana Prado']);

        DB::enableQueryLog();
        $this->assertFalse($customer->isColleagueThread());
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_an_empty_thread_says_conversation_not_customer(): void
    {
        $empty = Customer::withoutGlobalScope(Customer::THREADS_SCOPE)->create([
            'kind' => CustomerKind::Colleague, 'assigned_to' => $this->people['owner']->id, 'name' => 'Carla Dias',
        ]);

        $this->actingAs($this->people['owner'])
            ->get(route('customers.show', $empty))->customerPanel()
            ->assertOk()
            ->assertSee('Nenhuma interação registrada nesta conversa ainda.');
    }

    public function test_a_support_visit_with_writes_unlocked_does_not_reach_it(): void
    {
        $agent = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'email' => 'suporte@akop.pro',
            'password' => 'password',
        ]);
        $agent->forceFill(['is_superadmin' => true])->save();
        Tenancy::forget();

        $this->actingAs($agent);
        $this->post(route('superadmin.support.store', ['organizationId' => $this->organization->id]), ['password' => 'password'])->assertRedirect();
        $this->post(route('superadmin.support.writes'))->assertRedirect();

        $this->get(route('customers.show', $this->thread))->assertNotFound();
        $this->get(route('customers.index'))->assertOk()->assertSee('Marcos Silva')->assertDontSee('Pedro Lima');
        $this->get(route('media.show', ['media' => $this->message->attachment()]))->assertForbidden();
    }

    /** The superadmin evidence screen lists for the viewer, and the owner's own row stays on it. */
    public function test_the_message_log_shows_a_thread_only_to_its_owner(): void
    {
        $this->actingAs($this->people['owner']);

        $this->assertNotNull(MessageLog::query()->firstWhere('id', $this->message->id));
    }

    public function test_the_follow_up_and_the_assistant_never_see_a_thread(): void
    {
        $owner = $this->people['owner'];
        $this->thread->interactions()->update(['occurred_at' => now()->subDays(60)]);

        $stale = app(DashboardOverviewService::class)->needsFollowUp($owner)['customers'];
        $this->assertNotContains($this->thread->id, collect($stale)->pluck('id')->all());

        $this->assertTrue(app(ResolveCustomer::class)->handle($owner, 'Pedro Lima')->isEmpty());
        $this->assertTrue(app(ResolveCustomer::class)->handle($owner, '5520987650002')->isEmpty());
    }

    // -------------------------------------------- what a thread is not

    /**
     * The routes that treat the record as somebody being sold to. Two are paid
     * model calls; hiding their panels is not enough while the routes answer.
     */
    public static function sellRoutes(): array
    {
        return [
            'recommendation' => ['post', 'customers.recommendation.store'],
            'reread from scratch' => ['post', 'customers.conversation-insight.store'],
            'conversation insight' => ['get', 'customers.conversation-insight.show'],
            'negócio' => ['post', 'customers.deals.store'],
            'registration' => ['patch', 'customers.update'],
            'company' => ['get', 'customers.company.edit'],
            'preview panel' => ['get', 'customers.preview'],
        ];
    }

    #[DataProvider('sellRoutes')]
    public function test_a_thread_refuses_what_treats_it_as_a_customer(string $method, string $route): void
    {
        TunedAgent::fake();
        $this->actingAs($this->people['owner']);

        $this->json($method, route($route, $this->thread), ['name' => 'Outro nome', 'title' => 'Plano'])->assertForbidden();

        TunedAgent::assertNeverPrompted();
    }

    /** What a thread does take: its agenda and its log. */
    public function test_the_owner_writes_the_threads_agenda_and_log(): void
    {
        $this->actingAs($this->people['owner']);

        $this->postJson(route('customers.agenda.store', $this->thread), ['kind' => 'task', 'title' => 'Ligar pro Pedro'])->assertOk();
        $this->postJson(route('customers.interactions.store', $this->thread), ['type' => 'note', 'content' => 'Falei com o Pedro'])->assertOk();

        $this->assertSame(1, AgendaEntry::where('customer_id', $this->thread->id)->where('title', 'Ligar pro Pedro')->count());
        $this->assertSame(1, Interaction::where('customer_id', $this->thread->id)->where('content', 'Falei com o Pedro')->count());
    }

    /** `concluir N` reads the seller's own entries through the customer's owner. */
    public function test_concluir_ticks_off_a_threads_entry(): void
    {
        $owner = $this->people['owner'];
        $owner->forceFill(['whatsapp_number' => '5520900000001', 'whatsapp_verified_at' => now()])->save();
        AgendaEntry::where('title', 'Tarefa do Marcos')->delete();

        $this->deliver($owner, 'concluir');
        $reply = $this->deliver($owner, '1');

        $this->assertStringContainsString('Tarefa do Pedro', $reply);
        $this->assertTrue(AgendaEntry::firstWhere('title', 'Tarefa do Pedro')->done);
    }

    private function entry(Customer $customer, string $title): AgendaEntry
    {
        return $customer->agendaEntries()->create([
            'kind' => AgendaEntryKind::Task,
            'title' => $title,
            'source' => AgendaEntrySource::Manual,
            'due_date' => now()->toDateString(),
        ]);
    }
}
