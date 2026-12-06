<?php

namespace Tests\Feature;

use App\Enums\DealStatus;
use App\Enums\InteractionType;
use App\Enums\MessageStatus;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Services\DashboardOverviewService;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * "Visão geral" used to be entirely hardcoded arrays. This covers that every
 * number and list on it now comes from the salesperson's own real data —
 * `DashboardOverviewService` is exercised end to end through the rendered
 * page, the same way the rest of the suite tests screens rather than services
 * in isolation, because what matters is what a salesperson actually sees.
 */
class DashboardOverviewTest extends TestCase
{
    use RefreshesTenantDatabase;

    /**
     * The board is a deal board now, so what lands on it is a negotiation this
     * salesperson owns — not every customer they were assigned.
     */
    public function test_the_board_shows_only_this_salespersons_deals_by_stage(): void
    {
        $user = $this->signIn();
        $stranger = User::factory()->create(['organization_id' => $user->organization_id]);

        $mine = $this->customer($user, 'Ativa da Ana');
        Deal::start($mine, ['user_id' => $user->id, 'title' => 'Plano anual da Ana']);

        // Owned by a teammate — must not count towards Ana's board.
        $theirs = $this->customer($stranger, 'Cliente do Colega');
        Deal::start($theirs, ['user_id' => $stranger->id, 'title' => 'Negócio do Colega']);

        // A customer with no deal at all is on nobody's board, which is the
        // point of the board being about negotiations.
        $this->customer($user, 'Sem negócio');

        $this->get(route('profile.show', $user))
            ->assertOk()
            ->assertSee('Plano anual da Ana')
            ->assertSee('Interesse')
            ->assertDontSee('Negócio do Colega')
            ->assertDontSee('Sem negócio');
    }

    /**
     * Somebody whose last negotiation was lost, and who has said nothing since,
     * drops off the follow-up list.
     *
     * This is the rule that replaced `customers.stage`'s `inactive`/`churned`,
     * and it is derived rather than declared: nobody maintains a flag, the two
     * halves are things a person actually did.
     */
    public function test_a_customer_written_off_is_not_chased(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Perdida e quieta');

        $this->lost($customer, 'Plano anual', closedDaysAgo: 30);

        $this->assertSame(0, app(DashboardOverviewService::class)->needsFollowUp($user)['count']);
    }

    /**
     * A lost deal on its own is not being written off.
     *
     * People lose one negotiation and open another with the same customer, and
     * excluding them would hide exactly the relationship somebody is working.
     */
    public function test_a_lost_deal_with_a_newer_one_open_is_still_chased(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Perdeu uma, abriu outra');

        $this->lost($customer, 'Plano anual', closedDaysAgo: 30);
        Deal::start($customer, ['user_id' => $user->id, 'title' => 'Plano mensal']);

        $this->assertSame(1, app(DashboardOverviewService::class)->needsFollowUp($user)['count']);
    }

    /**
     * And somebody who wrote after the loss is talking to you again, whatever
     * the pipeline says.
     */
    public function test_a_customer_who_wrote_after_the_loss_is_still_chased(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Voltou a falar');

        $this->lost($customer, 'Plano anual', closedDaysAgo: 30);
        $this->message($customer, occurredAt: now()->subDays(20));

        $this->assertSame(1, app(DashboardOverviewService::class)->needsFollowUp($user)['count']);
    }

    /**
     * A customer with no deal at all is untouched by the rule — which is most
     * of them, and the reason the exclusion is narrow on purpose.
     */
    public function test_a_customer_with_no_deals_is_still_chased(): void
    {
        $user = $this->signIn();
        $this->customer($user, 'Nunca negociou');

        $this->assertSame(1, app(DashboardOverviewService::class)->needsFollowUp($user)['count']);
    }

    public function test_a_customer_with_no_recent_contact_counts_as_needing_follow_up(): void
    {
        $user = $this->signIn();

        $stale = $this->customer($user, 'Sumida');
        $this->message($stale, occurredAt: now()->subDays(12));

        $fresh = $this->customer($user, 'Em dia');
        $this->message($fresh, occurredAt: now()->subHours(2));

        // Never contacted at all — counts too, from day one.
        $this->customer($user, 'Nunca contatada');

        $this->assertSame(2, app(DashboardOverviewService::class)->needsFollowUp($user)['count']);
    }

    /**
     * The tiles and the greeting's tally were counts of things nobody asked to
     * be measured against — open deals, failed sends, customers past seven
     * days — and the response time beside them went with them. The page is a
     * board and an agenda; the figures are gone, not hidden.
     */
    public function test_the_home_carries_no_metric_tiles_and_no_response_time(): void
    {
        $this->travelTo(Carbon::parse('2026-09-08 15:00:00'));

        $user = $this->signIn();
        $answered = $this->customerFor($user, 'Marcos Silva');
        $this->whatsapp($user, $answered, 'in', '2026-09-08 09:00');
        $this->whatsapp($user, $answered, 'out', '2026-09-08 09:40');
        $this->message($this->customer($user, 'Falhou'), MessageStatus::Failed, now()->subDay());

        $this->get(route('profile.show', $user))
            ->assertOk()
            ->assertDontSee('Negócios em aberto')
            ->assertDontSee('Em negociação')
            ->assertDontSee('Sem contato 7+ dias')
            ->assertDontSee('Falhas de envio')
            ->assertDontSee('sem contato há mais de uma semana')
            ->assertDontSee('não foi entregue')
            ->assertDontSee('Seu tempo de resposta')
            ->assertDontSee('sem resposta até agora');
    }

    /**
     * The organization's name lives in the bar above the page now, as a tile of
     * its two initials until a logo is uploaded — and the old "AKOP Pro de"
     * line is gone.
     */
    public function test_the_organization_is_a_tile_of_initials_in_the_top_bar(): void
    {
        $user = User::factory()->admin()->create([
            'organization_id' => Organization::factory()->create(['name' => 'Aklimar Ltda']),
        ]);
        $this->actingAs($user);

        $this->get(route('profile.show', $user))
            ->assertOk()
            ->assertSeeInOrder(['id="org-brand-slot"', 'AL', 'Aklimar Ltda'], false)
            ->assertDontSee('AKOP Pro de')
            ->assertSee('Enviar logo');
    }

    public function test_a_salesperson_sees_the_mark_but_not_the_upload(): void
    {
        $user = $this->signIn();

        $this->get(route('profile.show', $user))
            ->assertOk()
            ->assertSee('id="org-brand-slot"', false)
            ->assertDontSee('Enviar logo');
    }

    public static function organizationNames(): array
    {
        return [
            'two words' => ['Aklimar Ltda', 'AL'],
            'three words use the first two' => ['Casa do Pão', 'CD'],
            'one word uses its first two letters' => ['Aklimar', 'AK'],
            'accents survive, upper-cased' => ['ágil Soluções', 'ÁS'],
            'extra spaces are ignored' => ['  Beta   Gama ', 'BG'],
            'a single letter' => ['X', 'X'],
        ];
    }

    #[DataProvider('organizationNames')]
    public function test_the_initials_of_an_organization(string $name, string $expected): void
    {
        $this->assertSame($expected, (new Organization(['name' => $name]))->initials());
    }

    /**
     * The connection's health reaches the home through the WhatsApp setup
     * card (`WhatsappSetupTest` covers it state by state); these go through
     * the real page, with a handset paired, the way a person meets them.
     */
    public function test_it_asks_for_the_handset_when_there_is_none(): void
    {
        config()->set('services.whatsapp.assistant.number', '5520999999999');

        $user = $this->signIn();

        $this->get(route('profile.show', $user))
            ->assertOk()
            ->assertSee('Cadastre e confirme seu telefone');
    }

    public function test_it_warns_when_the_whatsapp_token_has_expired(): void
    {
        $user = $this->signInPaired();
        $this->whatsappNumber($user, tokenExpiresAt: now()->subDay());

        $this->get(route('profile.show', $user))
            ->assertOk()
            ->assertSee('A conexão com o AKOP Pro expirou');
    }

    public function test_it_warns_when_the_number_has_gone_silent(): void
    {
        $user = $this->signInPaired();
        $this->whatsappNumber($user, lastEventAt: now()->subDays(15));

        $this->get(route('profile.show', $user))
            ->assertOk()
            ->assertSee('Seu WhatsApp está sem sinal')
            ->assertSee('há mais de 10 dias');
    }

    /**
     * A line assigned before the pairing that has since dropped: step 1 is
     * open, and step 2 says what is wrong rather than reading as locked.
     */
    public function test_a_dropped_line_is_flagged_even_before_the_handset_is_paired(): void
    {
        config()->set('services.whatsapp.assistant.number', '5520999999999');

        $user = $this->signIn();
        $this->whatsappNumber($user, tokenExpiresAt: now()->subDay());

        $this->get(route('profile.show', $user))
            ->assertOk()
            ->assertSee('Cadastre e confirme seu telefone')
            ->assertSee('A conexão do seu WhatsApp caiu e espera por esta etapa')
            ->assertSee('Resolver');
    }

    public function test_a_healthy_connection_shows_no_warning(): void
    {
        $user = $this->signInPaired();
        $this->whatsappNumber($user, lastEventAt: now()->subHours(2));

        $this->get(route('profile.show', $user))
            ->assertOk()
            ->assertSee('Seu WhatsApp está no AKOP Pro')
            ->assertDontSee('Reconectar')
            ->assertDontSee('expirou')
            ->assertDontSee('sem sinal');
    }

    public function test_weekly_tasks_are_sorted_by_the_soonest_due_date_first(): void
    {
        // Frozen on a Thursday. With a relative "now" the three-day task landed
        // on a different weekday every run — inside the week on a Monday, past
        // its end on a Thursday — so this failed or passed depending on the day
        // the suite happened to run, which reads as flakiness rather than the
        // boundary bug it actually was.
        $this->travelTo('2026-08-13 09:00:00');

        $user = $this->signIn();
        $customer = $this->customer($user, 'Aklimar');

        // Sunday — the last day of the week, and the case that was dropped.
        $this->task($customer, 'Enviar contrato', now()->addDays(3));
        $this->task($customer, 'Ligar de manhã', now()->addDay());
        // No due date — nothing to expire, never shows here.
        $this->task($customer, 'Sem prazo', null);
        // Due date past the end of this week — not "da semana".
        $this->task($customer, 'Mês que vem', now()->addWeeks(3));

        $content = $this->get(route('profile.show', $user))->assertOk()->getContent();

        $this->assertStringContainsString('Ligar de manhã', $content);
        $this->assertStringContainsString('Enviar contrato', $content);
        $this->assertStringNotContainsString('Sem prazo', $content);
        $this->assertStringNotContainsString('Mês que vem', $content);

        $this->assertLessThan(
            strpos($content, 'Enviar contrato'),
            strpos($content, 'Ligar de manhã'),
        );
    }

    /**
     * The exact edge, stated as dates rather than offsets.
     *
     * `endOfWeek()` reads Carbon's locale, and `AppServiceProvider` sets it to
     * `pt_BR`, where the week runs Sunday to Saturday — so the agenda used to
     * stop on Saturday night and a task due Sunday was not "da semana". This
     * pins the rule to the service instead of to a display setting: change
     * `WEEK_ENDS_ON`, or drop the argument and let the locale decide again, and
     * this goes red.
     */
    public function test_the_week_runs_through_sunday_whatever_the_locale_says(): void
    {
        $this->travelTo('2026-08-13 09:00:00'); // uma quinta-feira

        $user = $this->signIn();
        $customer = $this->customer($user, 'Aklimar');

        $this->task($customer, 'Vence no sábado', Carbon::parse('2026-08-15 18:00:00'));
        $this->task($customer, 'Vence no domingo', Carbon::parse('2026-08-16 18:00:00'));
        $this->task($customer, 'Vence na segunda', Carbon::parse('2026-08-17 09:00:00'));

        $content = $this->get(route('profile.show', $user))->assertOk()->getContent();

        $this->assertStringContainsString('Vence no sábado', $content);
        $this->assertStringContainsString('Vence no domingo', $content);
        $this->assertStringNotContainsString('Vence na segunda', $content);
    }

    public function test_a_task_completed_this_week_still_shows_struck_through(): void
    {
        // Frozen for the same reason as the sorting test: two days out crosses
        // the end of the week on a Friday and not on a Monday.
        $this->travelTo('2026-08-13 09:00:00');

        $user = $this->signIn();
        $customer = $this->customer($user, 'Aklimar');

        $this->task($customer, 'Já feita', now()->addDays(2), done: true);

        $this->get(route('profile.show', $user))
            ->assertOk()
            ->assertSee('Já feita')
            ->assertSee('Concluída')
            ->assertSee('line-through', false);
    }

    public function test_an_overdue_task_still_shows_up_as_carried_over(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Aklimar');

        $this->task($customer, 'Atrasada da semana passada', now()->subDays(4));

        $this->get(route('profile.show', $user))
            ->assertOk()
            ->assertSee('Atrasada da semana passada')
            ->assertSee('Venceu');
    }

    private function whatsapp(User $seller, Customer $customer, string $direction, string $at): Interaction
    {
        return Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $seller->id,
            'type' => InteractionType::WhatsApp,
            'content' => 'mensagem',
            'occurred_at' => $at,
            'metadata' => ['direction' => $direction],
        ]);
    }

    private function customerFor(User $owner, string $name): Customer
    {
        return Customer::create([
            'name' => $name,
            'assigned_to' => $owner->id,
            'created_by' => $owner->id,
        ]);
    }

    /**
     * Signed in with a paired handset and AKOP Pro's own number configured —
     * what it takes for the setup card to be past step 1.
     */
    private function signInPaired(): User
    {
        config()->set('services.whatsapp.assistant.number', '5520999999999');

        $user = $this->signIn();
        $user->forceFill(['whatsapp_number' => '5520900000000', 'whatsapp_verified_at' => now()])->save();

        return $user;
    }

    private function signIn(): User
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        $this->actingAs($user);

        return $user;
    }

    /**
     * A negotiation this customer lost, closed on a given day and with nothing
     * said since.
     */
    private function lost(Customer $customer, string $title, int $closedDaysAgo): Deal
    {
        $deal = Deal::start($customer, [
            'user_id' => $customer->assigned_to,
            'title' => $title,
            'opened_at' => now()->subDays($closedDaysAgo + 30),
        ], DealStatus::Lost);

        // `moveTo` stamps "now"; these fixtures are about a loss that happened
        // a while ago.
        $deal->forceFill(['closed_at' => now()->subDays($closedDaysAgo)])->save();

        return $deal->fresh();
    }

    private function customer(User $owner, string $name): Customer
    {
        return Customer::withoutGlobalScopes()->create([
            'organization_id' => $owner->organization_id,
            'assigned_to' => $owner->id,
            'created_by' => $owner->id,
            'name' => $name,
        ]);
    }

    private function message(
        Customer $customer,
        MessageStatus $status = MessageStatus::Sent,
        ?\DateTimeInterface $occurredAt = null,
    ): Interaction {
        return Interaction::withoutGlobalScopes()->create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'user_id' => $customer->assigned_to,
            'type' => InteractionType::WhatsApp,
            'content' => 'Mensagem de teste',
            'occurred_at' => $occurredAt ?? now(),
            'metadata' => [
                'direction' => 'out',
                'wa_status' => $status->value,
            ],
        ]);
    }

    private function task(Customer $customer, string $title, ?\DateTimeInterface $dueDate, bool $done = false): AgendaEntry
    {
        return AgendaEntry::withoutGlobalScopes()->create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'title' => $title,
            'due_date' => $dueDate,
            'done' => $done,
        ]);
    }

    private function whatsappNumber(User $owner, ?\DateTimeInterface $tokenExpiresAt = null, ?\DateTimeInterface $lastEventAt = null): WhatsappNumber
    {
        $account = WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $owner->organization_id,
            'user_id' => $owner->id,
            'waba_id' => 'waba-'.uniqid(),
            'access_token' => 'test-token',
            'token_expires_at' => $tokenExpiresAt,
        ]);

        return WhatsappNumber::withoutGlobalScopes()->create([
            'organization_id' => $owner->organization_id,
            'whatsapp_account_id' => $account->id,
            'user_id' => $owner->id,
            'phone_number_id' => 'phone-'.uniqid(),
            'display_phone_number' => '+55 20 90000-0000',
            'last_event_at' => $lastEventAt ?? now(),
        ]);
    }
}
