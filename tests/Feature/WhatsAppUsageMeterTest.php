<?php

namespace Tests\Feature;

use App\Actions\Assistant\NotifySeller;
use App\Actions\Assistant\SendAssistantReply;
use App\Actions\WhatsApp\SendWhatsAppMessage;
use App\Actions\WhatsApp\SendWhatsAppTemplate;
use App\Enums\AssistantNotice;
use App\Enums\UsageFeature;
use App\Enums\UsageKind;
use App\Enums\UsagePayer;
use App\Events\WhatsAppMessageSent;
use App\Jobs\SendAccessNotice;
use App\Models\Organization;
use App\Models\UsageEvent;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use App\Support\Usage\Measured;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * What each organization's WhatsApp traffic costs, and whose money it is.
 *
 * The AI half of the meter measures one payer; this half is the reason `payer`
 * exists at all. A template the assistant sends is AKOP Pro's money; a message
 * a salesperson sends to a customer leaves through the organization's own WABA
 * and is theirs. The console shows both and never adds them, so every test
 * here asserts the payer as well as the number.
 *
 * Driven through the real send actions rather than by dispatching the event —
 * the opposite choice from `AiUsageMeterTest`, and for the same reason. There,
 * the package's fake reported zero tokens and would have made the arithmetic
 * untestable; here the wiring *is* the risk: which of the three send paths a
 * message took is exactly what decides the payer.
 */
class WhatsAppUsageMeterTest extends TestCase
{
    use RefreshesTenantDatabase;

    /**
     * How the Graph API answers, as a factory rather than a stub URL.
     *
     * `Http::fake()` *accumulates* stubs and the first one that matches wins,
     * so a second `fake(['*' => …])` inside a test never replaces the one set
     * up here — it is silently ignored, and a test asserting on a refused send
     * quietly exercises a successful one instead. Routing every answer through
     * one closure the tests reassign is what makes the override actually take.
     */
    private \Closure $graph;

    protected function setUp(): void
    {
        parent::setUp();

        $this->graph = fn () => Http::response(['messages' => [['id' => 'wamid.SENT']]]);

        config([
            'services.whatsapp.assistant.phone_number_id' => 'ASSISTANT-NUMBER-ID',
            'services.whatsapp.assistant.token' => 'assistant-token',
            'services.whatsapp.assistant.number' => '5520999999999',
            // `assistant:install-templates` refuses to run without it. It was
            // read from the developer's own .env until CI, which has none,
            // ran this test.
            'services.whatsapp.assistant.waba_id' => 'ASSISTANT-WABA-ID',

            // Pinned, for the same reason the AI prices are: a rate card update
            // should break the test that reviews the rate card, not every test
            // that happens to send a message. `UsagePricesTest` is the one that
            // reads the real table.
            'akop.usage.version' => 'test-prices',
            'akop.usage.whatsapp_currency' => 'BRL',
            'akop.usage.whatsapp_prices' => [
                'marketing' => 0.0625,
                'utility' => 0.0080,
                'service' => 0.0350,
            ],
            'akop.usage.whatsapp_free_service_messages' => 1000,
        ]);

        Http::preventStrayRequests();
        Http::fake(fn () => ($this->graph)());
    }

    // ------------------------------------------------------------ AKOP's money

    /**
     * The gap Fase A left open, and the only WhatsApp money anybody spends
     * today: an approved UTILITY template, sent from AKOP Pro's own number,
     * outside any 24h window by construction.
     */
    public function test_a_notice_template_is_charged_to_akop(): void
    {
        $seller = $this->pairedSeller();

        app(NotifySeller::class)->handle($seller, AssistantNotice::TodayAgenda, ['Ana', '2 itens', 'Enviar a proposta — Marcos; Reunião — Ana às 15:00']);

        $event = UsageEvent::sole();

        $this->assertSame(UsageFeature::NoticeTemplate, $event->feature);
        $this->assertSame(UsageKind::WhatsappOutbound, $event->kind);
        $this->assertSame(UsagePayer::Akop, $event->payer);
        $this->assertSame('meta', $event->provider);
        $this->assertSame('utility', $event->units['category']);
        $this->assertSame(1, $event->units['messages']);
        $this->assertSame(8_000, $event->cost_micros);
        $this->assertSame('BRL', $event->currency);
        $this->assertSame($seller->organization_id, $event->organization_id);
    }

    /**
     * A free-form answer to the salesperson, inside the window they opened by
     * writing to us. Meta charges for it since 2026-10-01 but not for the first
     * 1,000 a month per number, so a quiet number records zero — and still
     * records the message, because the volume is what says how close it is to
     * the allowance.
     */
    public function test_an_assistant_reply_inside_the_allowance_is_recorded_free_and_charged_to_akop(): void
    {
        $seller = $this->pairedSeller();

        app(SendAssistantReply::class)->handle($seller, 'O briefing do Marcos está pronto.');

        $event = UsageEvent::sole();

        $this->assertSame(UsageFeature::AssistantReply, $event->feature);
        $this->assertSame(UsagePayer::Akop, $event->payer);
        $this->assertSame('service', $event->units['category']);

        // Zero, not null: free is a fact here, and a different one from
        // "we have no price for this".
        $this->assertSame(0, $event->cost_micros);
        $this->assertTrue($event->units['within_allowance']);
        $this->assertSame('ASSISTANT-NUMBER-ID', $event->units['phone_number_id']);
    }

    /**
     * The lever's cost — "novo acesso confirmado" after a handset sign-in, and
     * the answer to ENCERRAR — on a line of its own, through the real send.
     */
    public function test_an_access_notice_is_charged_to_akop_under_its_own_feature(): void
    {
        $seller = $this->pairedSeller();

        // The job enters the tenant itself; the worker running it has none.
        Tenancy::forget();

        (new SendAccessNotice($seller->organization_id, $seller->id, SendAccessNotice::SIGNED_IN))
            ->handle(app(SendWhatsAppMessage::class));

        Tenancy::useId($seller->organization_id);

        $event = UsageEvent::sole();

        $this->assertSame(UsageFeature::AccessNotice, $event->feature);
        $this->assertSame(UsagePayer::Akop, $event->payer);
        $this->assertSame('service', $event->units['category']);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'ASSISTANT-NUMBER-ID')
            && $request['to'] === '5520981234567');
    }

    // ---------------------------------------------------- the organization's

    /**
     * The other payer. This leaves through the organization's own WABA, so it
     * lands on their invoice from Meta and never on ours — which is the entire
     * reason a single "total" would be nobody's bill.
     */
    public function test_a_message_to_a_customer_is_charged_to_the_organization(): void
    {
        Queue::fake();

        $number = $this->connectedNumber();

        app(SendWhatsAppMessage::class)->from($number, '5520988880001', 'Bom dia!');

        $event = UsageEvent::sole();

        $this->assertSame(UsageFeature::CustomerMessage, $event->feature);
        $this->assertSame(UsagePayer::Organization, $event->payer);
        $this->assertSame('service', $event->units['category']);
        $this->assertSame(0, $event->cost_micros);
    }

    /**
     * Sent by a worker, with nobody signed in: the line's owner is whose
     * message it was (docs-and-specs/billing.md, "Per-seller attribution").
     */
    public function test_a_message_nobody_signed_in_sent_is_the_line_owners(): void
    {
        Queue::fake();

        $number = $this->connectedNumber();
        auth()->logout();
        $this->app['auth']->forgetGuards();

        app(SendWhatsAppMessage::class)->from($number, '5520988880001', 'Bom dia!');

        $this->assertSame($number->user_id, UsageEvent::sole()->user_id);
    }

    // -------------------------------------------------------------- allowance

    /**
     * Meta charges for the 1,001st service message a number sends in a month,
     * and not before. The row carries the price it was charged at, in reais.
     */
    public function test_service_messages_are_charged_once_the_allowance_is_used_up(): void
    {
        config(['akop.usage.whatsapp_free_service_messages' => 2]);
        $this->distinctMessageIds();

        $seller = $this->pairedSeller();

        foreach (['um', 'dois', 'três'] as $text) {
            app(SendAssistantReply::class)->handle($seller, "Resposta {$text}.");
        }

        $this->assertSame(
            [0, 0, 35_000],
            UsageEvent::orderBy('id')->pluck('cost_micros')->all(),
        );
        $this->assertSame(['BRL'], UsageEvent::distinct()->pluck('currency')->all());
        $this->assertSame(
            [true, true, false],
            UsageEvent::orderBy('id')->get()->map(fn ($event) => $event->units['within_allowance'])->all(),
        );
    }

    /**
     * The allowance is for service messages. A utility template is charged from
     * the first one, however empty the counter is.
     */
    public function test_a_utility_template_never_draws_on_the_allowance(): void
    {
        $this->distinctMessageIds();

        $seller = $this->pairedSeller();

        app(NotifySeller::class)->handle($seller, AssistantNotice::TodayAgenda, ['Ana', '2 itens', 'Enviar a proposta — Marcos; Reunião — Ana às 15:00']);

        $this->assertSame(8_000, UsageEvent::sole()->cost_micros);
        $this->assertSame(0, DB::table('whatsapp_service_counters')->count());
    }

    /**
     * **Why the counter is not a `COUNT(*)` over `usage_events`.** The assistant
     * answers every organization from one number, so its allowance is shared:
     * the second organization's reply is the one past the limit, though neither
     * organization could ever see the other's rows.
     */
    public function test_the_allowance_of_a_number_is_shared_across_organizations(): void
    {
        config(['akop.usage.whatsapp_free_service_messages' => 1]);
        $this->distinctMessageIds();

        $first = $this->pairedSeller();
        app(SendAssistantReply::class)->handle($first, 'Para a primeira organização.');

        $second = $this->pairedSeller('5520982222222');
        app(SendAssistantReply::class)->handle($second, 'Para a segunda organização.');

        $this->assertSame(35_000, UsageEvent::sole()->cost_micros);

        Tenancy::useId($first->organization_id);
        $this->assertSame(0, UsageEvent::sole()->cost_micros);
    }

    /**
     * A redelivered event is the same message, and counting it twice would use
     * up a free message that was never sent.
     */
    public function test_a_message_counted_twice_does_not_use_up_the_allowance_twice(): void
    {
        config(['akop.usage.whatsapp_free_service_messages' => 2]);

        $seller = $this->pairedSeller();

        Measured::as(UsageFeature::AssistantReply, function () {
            event(new WhatsAppMessageSent('wamid.UM', 'ASSISTANT-NUMBER-ID'));
            event(new WhatsAppMessageSent('wamid.UM', 'ASSISTANT-NUMBER-ID'));
            event(new WhatsAppMessageSent('wamid.DOIS', 'ASSISTANT-NUMBER-ID'));
            event(new WhatsAppMessageSent('wamid.TRES', 'ASSISTANT-NUMBER-ID'));
        });

        $this->assertSame(3, UsageEvent::count());
        $this->assertSame(3, (int) DB::table('whatsapp_service_counters')->value('messages'));
        $this->assertSame(35_000, (int) UsageEvent::sum('cost_micros'));
        $this->assertNotNull($seller);
    }

    /**
     * Meta's month, and the app's: the count starts over on the first.
     */
    public function test_the_allowance_starts_over_each_month(): void
    {
        config(['akop.usage.whatsapp_free_service_messages' => 1]);
        $this->distinctMessageIds();

        $seller = $this->pairedSeller();

        $this->travelTo(now()->startOfMonth()->addDays(3));
        app(SendAssistantReply::class)->handle($seller, 'Primeira do mês.');
        app(SendAssistantReply::class)->handle($seller, 'Segunda do mês.');

        $this->travelTo(now()->startOfMonth()->addMonthNoOverflow()->addDays(3));
        app(SendAssistantReply::class)->handle($seller, 'Primeira do mês seguinte.');

        $this->assertSame([0, 35_000, 0], UsageEvent::orderBy('id')->pluck('cost_micros')->all());
    }

    /**
     * A message with no number to count it against cannot be granted an
     * allowance nobody is keeping — that would under-report, which is the
     * direction a meter must not err in.
     */
    public function test_a_message_with_no_number_is_charged_in_full(): void
    {
        $this->pairedSeller();

        Measured::as(UsageFeature::AssistantReply, fn () => event(new WhatsAppMessageSent('wamid.SEM-NUMERO', null)));

        $event = UsageEvent::sole();

        $this->assertSame(35_000, $event->cost_micros);
        $this->assertFalse($event->units['within_allowance']);
        $this->assertSame(0, DB::table('whatsapp_service_counters')->count());
    }

    // ------------------------------------------------------------- invariants

    /**
     * A refused send costs nothing. Recording it would report spend that never
     * happened — the one direction of error that inflates a bill nobody owes.
     */
    public function test_a_refused_send_is_not_billed(): void
    {
        $this->graph = fn () => Http::response(['error' => ['message' => 'Recipient phone number not in allowed list']], 400);

        $seller = $this->pairedSeller();

        app(NotifySeller::class)->handle($seller, AssistantNotice::TodayAgenda, ['Ana', '2 itens', 'Enviar a proposta — Marcos; Reunião — Ana às 15:00']);

        $this->assertSame(0, UsageEvent::count());
    }

    /**
     * Meta's own message id is the idempotency key, exactly as the invocation
     * id is on the AI side.
     */
    public function test_the_same_message_is_never_billed_twice(): void
    {
        $this->pairedSeller();

        Measured::as(UsageFeature::NoticeTemplate, function () {
            app(SendWhatsAppTemplate::class)->handle('5520988880001', 'clientes_parados', ['Ana']);
            app(SendWhatsAppTemplate::class)->handle('5520988880001', 'clientes_parados', ['Ana']);
        });

        $this->assertSame(1, UsageEvent::count());
    }

    /**
     * The mirror case, and the one that would lose money quietly. Laravel turns
     * `where('invocation_id', null)` into `IS NULL`, so matching on a missing
     * id would find the previous idless row and overwrite it — every send Meta
     * answered without an id collapsing into a single event.
     */
    public function test_messages_meta_answered_without_an_id_are_counted_separately(): void
    {
        $this->graph = fn () => Http::response(['messages' => [[]]]);

        $this->pairedSeller();

        Measured::as(UsageFeature::NoticeTemplate, function () {
            app(SendWhatsAppTemplate::class)->handle('5520988880001', 'clientes_parados', ['Ana']);
            app(SendWhatsAppTemplate::class)->handle('5520988880002', 'clientes_parados', ['Bia']);
        });

        $this->assertSame(2, UsageEvent::count());
        $this->assertSame(16_000, (int) UsageEvent::sum('cost_micros'));
    }

    /**
     * **The two meters share one channel, so each has to refuse the other's
     * work.** A model call still in scope when a message goes out would
     * otherwise label that message an AI call — and, because a model call is
     * AKOP's, move a cost off the organization that incurred it.
     */
    public function test_an_ai_feature_left_in_context_does_not_label_a_message(): void
    {
        Log::spy();

        $this->pairedSeller();

        Measured::as(UsageFeature::Briefing, fn () => app(SendWhatsAppTemplate::class)
            ->handle('5520988880001', 'clientes_parados', ['Ana']));

        $this->assertSame(0, UsageEvent::count());
        Log::shouldHaveReceived('warning')->with('WhatsApp message not metered', \Mockery::any())->once();
    }

    /**
     * And the same in reverse: a WhatsApp feature in scope must not attribute
     * an AI call, which would bill a model call to the organization.
     */
    public function test_a_whatsapp_feature_left_in_context_does_not_label_an_ai_call(): void
    {
        Log::spy();

        $user = $this->pairedSeller();
        $this->actingAs($user);

        Measured::as(UsageFeature::CustomerMessage, fn () => event(new AgentPrompted(
            'inv-1',
            $this->createStub(AgentPrompt::class),
            new AgentResponse(
                'inv-1',
                'resposta',
                new TextUsage(inputTokens: 1_000),
                new Meta('anthropic', 'claude-sonnet-5'),
            ),
        )));

        $this->assertSame(0, UsageEvent::count());
        Log::shouldHaveReceived('warning')->with('AI call not metered', \Mockery::any())->once();
    }

    /**
     * The invariant that outranks the meter, restated for this half: a listener
     * that throws propagates out of the dispatcher and into the middle of the
     * send. A notice is a courtesy on top of work that already succeeded, and
     * bookkeeping must never be able to fail it.
     */
    public function test_a_broken_meter_never_breaks_the_send(): void
    {
        $seller = $this->pairedSeller();

        // A failure the write can genuinely hit: `price_version` comes from
        // config and is a varchar(255), which PostgreSQL rejects outright.
        config(['akop.usage.version' => str_repeat('versao-absurdamente-longa-', 20)]);

        $delivered = app(NotifySeller::class)
            ->handle($seller, AssistantNotice::TodayAgenda, ['Ana', '2 itens', 'Enviar a proposta — Marcos; Reunião — Ana às 15:00']);

        // The message went out and the caller was told so, while the row that
        // should have recorded it blew up inside the listener.
        $this->assertNotNull($delivered);
        $this->assertSame(0, UsageEvent::count());
        Http::assertSentCount(1);
    }

    /**
     * A job leaves no tenant behind, so whatever sends from one must enter its
     * own — and the row is written under RLS like every other tenant row.
     * `QUEUE_CONNECTION=sync` would hide this by running inside the request
     * that dispatched it. The meter refuses and says so; `NotifySeller` is why
     * a notice never gets here without one.
     */
    public function test_a_send_with_no_tenant_is_not_recorded(): void
    {
        Log::spy();

        $seller = $this->pairedSeller();
        $organizationId = $seller->organization_id;

        Tenancy::forget();

        Measured::as(UsageFeature::NoticeTemplate, fn () => app(SendWhatsAppTemplate::class)->handle(
            $seller->whatsapp_number,
            AssistantNotice::TodayAgenda->template(),
            ['Ana', '2 itens', 'Enviar a proposta'],
        ));

        Tenancy::useId($organizationId);

        $this->assertSame(0, UsageEvent::count());
        Log::shouldHaveReceived('warning')->with('WhatsApp message not metered', \Mockery::any())->once();
    }

    public function test_a_notice_from_a_job_with_no_tenant_is_metered_all_the_same(): void
    {
        $seller = $this->pairedSeller();
        $organizationId = $seller->organization_id;

        Tenancy::forget();

        app(NotifySeller::class)->handle($seller, AssistantNotice::TodayAgenda, ['Ana', '2 itens', 'Enviar a proposta']);

        Tenancy::useId($organizationId);

        $this->assertSame(1, UsageEvent::count());
    }

    /**
     * The category is read off the feature, and it is only right because every
     * template this app installs is UTILITY. Adding a MARKETING one — eight
     * times the price — has to break something, and this is it.
     */
    public function test_every_template_the_app_installs_is_the_category_it_is_priced_as(): void
    {
        $this->pairedSeller();

        $this->graph = fn () => Http::response(['id' => 'TEMPLATE-1', 'status' => 'PENDING']);

        $this->artisan('assistant:install-templates')->assertSuccessful();

        Http::assertSent(function ($request) {
            if (! isset($request['category'])) {
                return true;
            }

            $this->assertSame(
                UsageFeature::NoticeTemplate->whatsappCategory()->value,
                strtolower($request['category']),
            );

            return true;
        });
    }

    // ---------------------------------------------------------------- fixtures

    /**
     * A message id per send, because the meter treats a repeated id as the same
     * message — which is what the default `wamid.SENT` would make every send in
     * a test about counting them.
     */
    private function distinctMessageIds(): void
    {
        $sent = 0;

        $this->graph = function () use (&$sent) {
            $sent++;

            return Http::response(['messages' => [['id' => "wamid.SENT-{$sent}"]]]);
        };
    }

    private function pairedSeller(string $number = '5520981234567'): User
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'whatsapp_number' => $number,
            'whatsapp_verified_at' => now(),
            'whatsapp_notices' => true,
        ]);

        Tenancy::useId($user->organization_id);

        return $user;
    }

    private function connectedNumber(): WhatsappNumber
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
        ]);

        $this->actingAs($user);
        Tenancy::useId($user->organization_id);

        $account = WhatsappAccount::create([
            'user_id' => $user->id,
            'waba_id' => 'WABA-1',
            'access_token' => 'token-do-cliente',
            'token_expires_at' => null,
        ]);

        return WhatsappNumber::create([
            'whatsapp_account_id' => $account->id,
            'user_id' => $user->id,
            'phone_number_id' => 'PHONE-1',
            'display_phone_number' => '+55 20 99999-9999',
            'verified_name' => 'Loja',
        ]);
    }
}
