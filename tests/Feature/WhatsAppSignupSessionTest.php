<?php

namespace Tests\Feature;

use App\Enums\WhatsappSignupEvent;
use App\Jobs\ImportWhatsAppBusinessAppData;
use App\Models\User;
use App\Models\WhatsappSignupSession;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesWhatsAppGraph;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The "session logging" Meta requires from anyone onboarding WhatsApp Business
 * app users, and the trigger for importing the phone's data.
 */
class WhatsAppSignupSessionTest extends TestCase
{
    use FakesWhatsAppGraph;
    use RefreshesTenantDatabase;

    public function test_it_records_a_finished_session(): void
    {
        $user = $this->admin();

        $this->actingAs($user)
            ->postJson(route('whatsapp.signup.session'), [
                'payload' => [
                    'type' => 'WA_EMBEDDED_SIGNUP',
                    'event' => 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING',
                    'data' => [
                        'phone_number_id' => '2222',
                        'waba_id' => self::WABA,
                        'business_id' => 'business-1',
                    ],
                ],
            ])
            ->assertStatus(202);

        Tenancy::useId($user->organization_id);

        $session = WhatsappSignupSession::first();

        $this->assertSame('FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING', $session->event);
        $this->assertSame('2222', $session->phone_number_id);
        $this->assertSame($user->id, $session->user_id);
        $this->assertTrue($session->event()->isCoexistence());
    }

    /**
     * Abandonment is the most useful event for support: the popup belongs to
     * Meta, so current_step is the only clue about where the customer stopped.
     */
    public function test_it_records_an_abandoned_session_with_the_step(): void
    {
        $user = $this->admin();

        $this->actingAs($user)
            ->postJson(route('whatsapp.signup.session'), [
                'payload' => [
                    'type' => 'WA_EMBEDDED_SIGNUP',
                    'event' => 'CANCEL',
                    'data' => ['current_step' => 'WABA_SELECTION'],
                ],
            ])
            ->assertStatus(202);

        Tenancy::useId($user->organization_id);

        $this->assertSame('WABA_SELECTION', WhatsappSignupSession::first()->current_step);
    }

    /**
     * The one event Meta does not send. A failure rendered inside its own window
     * — an invalid business id, for one — closes the popup emitting no
     * postMessage at all: no FINISH, no CANCEL, no ERROR. Before this row, that
     * attempt existed nowhere, which is worse than the abandonment we do record:
     * support had nothing to read and the person had only a code that is not in
     * the documentation.
     */
    public function test_it_records_an_attempt_meta_closed_without_saying_anything(): void
    {
        $user = $this->admin();

        $this->actingAs($user)
            ->postJson(route('whatsapp.signup.session'), [
                'payload' => [
                    'type' => 'WA_EMBEDDED_SIGNUP',
                    'event' => 'CLOSED_WITHOUT_RESULT',
                    'source' => 'akop-pro',
                ],
            ])
            ->assertStatus(202);

        Tenancy::useId($user->organization_id);

        $session = WhatsappSignupSession::first();

        $this->assertSame(WhatsappSignupEvent::ClosedWithoutResult, $session->event());
        $this->assertSame($user->id, $session->user_id);

        // What separates our row from Meta's, in the payload as well as in the
        // value — the session logging App Review reads stays untouched.
        $this->assertSame('akop-pro', $session->payload['source']);
        $this->assertFalse($session->event()->isFinished());
    }

    /**
     * Meta adds events without warning. Keeping the row with the raw payload is
     * worth more than refusing what we do not recognize.
     */
    public function test_it_keeps_an_event_it_does_not_know(): void
    {
        $user = $this->admin();

        $this->actingAs($user)
            ->postJson(route('whatsapp.signup.session'), [
                'payload' => ['type' => 'WA_EMBEDDED_SIGNUP', 'event' => 'ALGO_NOVO'],
            ])
            ->assertStatus(202);

        Tenancy::useId($user->organization_id);

        $session = WhatsappSignupSession::first();

        $this->assertSame('ALGO_NOVO', $session->event);
        $this->assertNull($session->event());
    }

    public function test_it_requires_authentication(): void
    {
        $this->postJson(route('whatsapp.signup.session'), ['payload' => ['event' => 'FINISH']])
            ->assertUnauthorized();
    }

    /**
     * Connecting a WABA rewrites the whole organization's access_token and the
     * account's owner — it is an administrator's act, as UserRole itself says.
     * Being logged in was never enough, but until here it was all the code
     * asked for.
     */
    public function test_a_salesperson_cannot_connect_a_whatsapp_account(): void
    {
        Queue::fake();
        Http::fake();

        $seller = User::factory()->create();

        $this->actingAs($seller)
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'code-da-meta'])
            ->assertForbidden();

        $this->actingAs($seller)
            ->postJson(route('whatsapp.signup.session'), ['payload' => ['event' => 'FINISH']])
            ->assertForbidden();

        Http::assertNothingSent();

        Tenancy::useId($seller->organization_id);
        $this->assertSame(0, WhatsappSignupSession::count());
    }

    public function test_a_manager_cannot_connect_a_whatsapp_account_either(): void
    {
        Http::fake();

        $this->actingAs(User::factory()->manager()->create())
            ->postJson(route('whatsapp.signup.finish'), ['code' => 'code-da-meta'])
            ->assertForbidden();

        Http::assertNothingSent();
    }

    /**
     * The trigger for the 24h window: only an onboarding coming from the phone
     * app has a past to import.
     */
    public function test_it_imports_the_phone_data_after_a_coexistence_signup(): void
    {
        Queue::fake();
        $this->fakeGraph();

        $user = $this->renewingAdmin();

        $this->actingAs($user)
            ->postJson(route('whatsapp.signup.finish'), [
                'code' => 'code-da-meta',
                'session' => [
                    'event' => 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING',
                    'data' => ['phone_number_id' => '2222'],
                ],
            ])
            ->assertOk()
            ->assertJson(['reload' => 1]);

        Queue::assertPushed(
            ImportWhatsAppBusinessAppData::class,
            fn ($job) => $job->phoneNumberId === '2222' && $job->wabaId === self::WABA,
        );
    }

    public function test_finish_records_the_session_when_the_fire_and_forget_channel_did_not_arrive(): void
    {
        Queue::fake();
        $this->fakeGraph();

        $user = $this->renewingAdmin();

        $this->actingAs($user)
            ->postJson(route('whatsapp.signup.finish'), [
                'code' => 'code-da-meta',
                'session' => [
                    'type' => 'WA_EMBEDDED_SIGNUP',
                    'event' => 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING',
                    'session_id' => 'sessao-1',
                    'data' => [
                        'phone_number_id' => '2222',
                        'waba_id' => self::WABA,
                        'business_id' => 'business-1',
                    ],
                ],
            ])
            ->assertOk();

        Tenancy::useId($user->organization_id);

        $session = WhatsappSignupSession::firstWhere('session_id', 'sessao-1');

        $this->assertModelExists($session);
        $this->assertSame('FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING', $session->event);
        $this->assertSame('2222', $session->phone_number_id);
    }

    public function test_finish_does_not_duplicate_a_session_already_recorded_by_the_first_channel(): void
    {
        Queue::fake();
        $this->fakeGraph();

        $user = $this->renewingAdmin();

        $payload = [
            'type' => 'WA_EMBEDDED_SIGNUP',
            'event' => 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING',
            'session_id' => 'sessao-1',
            'data' => ['phone_number_id' => '2222'],
        ];

        $this->actingAs($user)
            ->postJson(route('whatsapp.signup.session'), ['payload' => $payload])
            ->assertStatus(202);

        $this->actingAs($user)
            ->postJson(route('whatsapp.signup.finish'), [
                'code' => 'code-da-meta',
                'session' => $payload,
            ])
            ->assertOk();

        Tenancy::useId($user->organization_id);

        $this->assertSame(1, WhatsappSignupSession::where('session_id', 'sessao-1')->where('event', $payload['event'])->count());
    }

    /**
     * A number registered directly on the Cloud API is born with no past — asking
     * for an import would be a call refused by Meta.
     */
    public function test_it_does_not_import_after_an_ordinary_signup(): void
    {
        Queue::fake();
        $this->fakeGraph();

        $this->actingAs($this->renewingAdmin())
            ->postJson(route('whatsapp.signup.finish'), [
                'code' => 'code-da-meta',
                'session' => ['event' => 'FINISH'],
            ])
            ->assertOk();

        Queue::assertNotPushed(ImportWhatsAppBusinessAppData::class);
    }

    /**
     * The gate belongs to the server, not to the disabled button on screen: with
     * no decision on record there is no connecting, and Meta is never even called
     * — the code is only exchanged after the check.
     */
    public function test_finish_refuses_a_connection_before_the_history_is_decided(): void
    {
        Queue::fake();
        $this->fakeGraph();

        // An admin without going through the helper: never answered about the history.
        $this->actingAs(User::factory()->admin()->create())
            ->postJson(route('whatsapp.signup.finish'), [
                'code' => 'code-da-meta',
                'session' => ['event' => 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING'],
            ])
            ->assertStatus(422);

        Http::assertNothingSent();
        Queue::assertNotPushed(ImportWhatsAppBusinessAppData::class);
        $this->assertDatabaseCount('whatsapp_accounts', 0);
    }

    /**
     * The session is the artifact App Review asks for and what support reads: it
     * is stored even when the connection stops at the gate.
     */
    public function test_finish_still_records_the_session_when_it_refuses(): void
    {
        Queue::fake();
        $this->fakeGraph();

        $this->actingAs(User::factory()->admin()->create())
            ->postJson(route('whatsapp.signup.finish'), [
                'code' => 'code-da-meta',
                'session' => [
                    'event' => 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING',
                    'session_id' => 'sessao-recusada',
                ],
            ])
            ->assertStatus(422);

        $this->assertDatabaseHas('whatsapp_signup_sessions', ['session_id' => 'sessao-recusada']);
    }

    /**
     * The decision travels in the job. Reading it in the worker would let a
     * change in `/organization`, made before the queue drained, silently alter what
     * happens to an onboarding that is already complete.
     */
    public function test_the_dispatched_job_carries_the_decision_in_force_at_the_connection(): void
    {
        Queue::fake();
        $this->fakeGraph();

        $this->actingAs($this->renewingAdmin(importHistory: true))
            ->postJson(route('whatsapp.signup.finish'), [
                'code' => 'code-da-meta',
                'session' => [
                    'event' => 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING',
                    'data' => ['phone_number_id' => '2222'],
                ],
            ])
            ->assertOk();

        Queue::assertPushed(
            ImportWhatsAppBusinessAppData::class,
            fn ($job) => $job->importHistory === true,
        );
    }

    public function test_the_dispatched_job_carries_a_refusal_to_import(): void
    {
        Queue::fake();
        $this->fakeGraph();

        $this->actingAs($this->renewingAdmin(importHistory: false))
            ->postJson(route('whatsapp.signup.finish'), [
                'code' => 'code-da-meta',
                'session' => [
                    'event' => 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING',
                    'data' => ['phone_number_id' => '2222'],
                ],
            ])
            ->assertOk();

        Queue::assertPushed(
            ImportWhatsAppBusinessAppData::class,
            fn ($job) => $job->importHistory === false,
        );
    }

    /**
     * With no number in the event, it imports through all of the WABA's: one
     * extra call is refused and that is that; failing to import loses the past for
     * good.
     */
    public function test_it_falls_back_to_every_number_of_the_waba(): void
    {
        Queue::fake();
        $this->fakeGraph();

        $this->actingAs($this->renewingAdmin())
            ->postJson(route('whatsapp.signup.finish'), [
                'code' => 'code-da-meta',
                'session' => ['event' => 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING'],
            ])
            ->assertOk();

        Queue::assertPushed(ImportWhatsAppBusinessAppData::class, 2);
    }

    public function test_it_imports_the_announced_number_only_for_the_waba_that_owns_it(): void
    {
        Queue::fake();
        $this->fakeGraph([self::WABA, 'SEGUNDO-WABA']);

        $this->actingAs($this->renewingAdmin())
            ->postJson(route('whatsapp.signup.finish'), [
                'code' => 'code-da-meta',
                'session' => [
                    'event' => 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING',
                    'data' => ['phone_number_id' => '2222'],
                ],
            ])
            ->assertOk();

        Queue::assertPushed(ImportWhatsAppBusinessAppData::class, 3);
        Queue::assertPushed(ImportWhatsAppBusinessAppData::class, fn ($job) => $job->wabaId === self::WABA && $job->phoneNumberId === '2222');
        Queue::assertPushed(ImportWhatsAppBusinessAppData::class, fn ($job) => $job->wabaId === 'SEGUNDO-WABA' && $job->phoneNumberId === '4444');
        Queue::assertPushed(ImportWhatsAppBusinessAppData::class, fn ($job) => $job->wabaId === 'SEGUNDO-WABA' && $job->phoneNumberId === '5555');
    }

    /**
     * The WABA's listing can lag behind the onboarding that just happened.
     * Discarding the announced number because it does not show up there yet would
     * lose precisely the import that motivated the flow.
     */
    public function test_it_still_imports_an_announced_number_no_waba_lists_yet(): void
    {
        Queue::fake();
        $this->fakeGraph();

        $this->actingAs($this->renewingAdmin())
            ->postJson(route('whatsapp.signup.finish'), [
                'code' => 'code-da-meta',
                'session' => [
                    'event' => 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING',
                    'data' => ['phone_number_id' => '9999'],
                ],
            ])
            ->assertOk();

        Queue::assertPushed(ImportWhatsAppBusinessAppData::class, 1);
        Queue::assertPushed(
            ImportWhatsAppBusinessAppData::class,
            fn ($job) => $job->wabaId === self::WABA && $job->phoneNumberId === '9999',
        );
    }

    /**
     * The popup flow has no redirect_uri — sending it would make Meta refuse the
     * code exchange.
     */
    public function test_it_exchanges_the_code_without_a_redirect_uri(): void
    {
        Queue::fake();
        $this->fakeGraph();

        $this->actingAs($this->renewingAdmin())
            ->postJson(route('whatsapp.signup.finish'), [
                'code' => 'code-da-meta',
                'session' => ['event' => 'FINISH'],
            ])
            ->assertOk();

        Http::assertSent(fn ($request) => ! str_contains($request->url(), 'oauth/access_token')
            || ! str_contains($request->url(), 'redirect_uri'));
    }

    /**
     * An admin whose WABAs are on record already: what reaches the import
     * fan-out now is a renewal, since a new number connects through the direct connection
     * (`ConnectWhatsappAccount::guardOnlyRenewals()`).
     */
    private function renewingAdmin(bool $importHistory = false): User
    {
        $admin = $this->admin($importHistory);
        $this->alreadyConnected($admin, [self::WABA, 'SEGUNDO-WABA']);

        return $admin;
    }
}
