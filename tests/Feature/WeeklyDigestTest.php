<?php

namespace Tests\Feature;

use App\Enums\UsageFeature;
use App\Mail\QueueStalled;
use App\Mail\SchedulerStalled;
use App\Mail\WeeklyDigest;
use App\Models\Organization;
use App\Models\SuperadminAuditLog;
use App\Models\UsageEvent;
use App\Models\User;
use App\Services\WeeklyDigestService;
use App\Support\Digest\AiFeatureWeek;
use App\Support\Digest\ScanTally;
use App\Support\Digest\WeeklyFigures;
use App\Support\Tenancy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The one message this application sends whether or not it found anything.
 *
 * Everything else scheduled here reports by exception, and does so on purpose:
 * a weekly "all clear" teaches its reader to filter it. The digest breaks that
 * rule because it is not an alarm — it carries the numbers a decision is being
 * made from, and a baseline with the quiet weeks removed is not a baseline.
 *
 * Which puts the weight of these tests on two things. The figures have to be
 * *right*, because nobody cross-checks a number in a routine e-mail; and the
 * two money columns must never be added together, because the layout is exactly
 * where somebody would be tempted to print one total.
 */
class WeeklyDigestTest extends TestCase
{
    // `RefreshesTenantDatabase` already carries LazilyRefreshDatabase, plus the
    // two database users the RLS policies need — and the digest reads across
    // every tenant, so it has to run against the real ones.
    use RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['akop.ops_email' => 'ops@akop.example']);
    }

    public function test_it_sends_the_week_to_the_operations_address(): void
    {
        Mail::fake();

        $this->artisan('akop:weekly-digest')->assertSuccessful();

        Mail::assertQueued(
            WeeklyDigest::class,
            fn (WeeklyDigest $mail) => $mail->hasTo('ops@akop.example'),
        );
    }

    /**
     * Queued, and the contrast is the point. `SchedulerStalled` and
     * `QueueStalled` refuse the queue because they report that the machinery is
     * down — handing those to it is how they arrive never. This one is ordinary
     * scheduled work, and a digest that failed to send is not itself an
     * emergency.
     */
    public function test_the_digest_is_queued_and_the_stall_alarms_are_not(): void
    {
        $this->assertInstanceOf(ShouldQueue::class, new WeeklyDigest($this->figures(), 'production'));
        $this->assertNotInstanceOf(ShouldQueue::class, new SchedulerStalled(now(), 30, 'production'));
        $this->assertNotInstanceOf(ShouldQueue::class, new QueueStalled(now(), 15, 'production'));
    }

    /**
     * Same rule as `akop:phone-duplicates --mail`: a report that silently cannot
     * be delivered is worse than none, because an empty inbox is also what a
     * quiet week looks like.
     */
    public function test_it_fails_out_loud_with_nowhere_to_write(): void
    {
        Mail::fake();
        config(['akop.ops_email' => null]);

        $this->artisan('akop:weekly-digest')->assertFailed();

        Mail::assertNothingOutgoing();
    }

    public function test_show_prints_the_figures_without_sending(): void
    {
        Mail::fake();

        $this->artisan('akop:weekly-digest --show')->assertSuccessful();

        Mail::assertNothingOutgoing();
    }

    /**
     * `--show` has to work where sending would not, or the first thing anybody
     * does on a fresh environment is fail at the step meant for inspecting.
     */
    public function test_show_works_with_no_address_configured(): void
    {
        config(['akop.ops_email' => null]);

        $this->artisan('akop:weekly-digest --show')->assertSuccessful();
    }

    /**
     * The invariant the rest of this codebase protects by *omission* —
     * `OrganizationUsage` has no `total()` and neither does `WeeklyFigures`. A
     * digest is the most likely place for one to reappear, because a table with
     * two money rows looks unfinished without a sum. It is nobody's invoice:
     * one column is what AKOP owes its providers, the other what customers owe
     * Meta through their own WABAs.
     */
    public function test_the_two_money_columns_are_never_added_together(): void
    {
        $this->assertFalse(
            method_exists(WeeklyFigures::class, 'total'),
            'WeeklyFigures grew a total(). The two columns are two different people’s money.',
        );

        $body = (new WeeklyDigest($this->figures(), 'testing'))->render();

        $this->assertStringNotContainsString('Total geral', $body);
    }

    public function test_a_quiet_week_and_a_loud_one_do_not_look_alike(): void
    {
        $quiet = new WeeklyDigest($this->figures(), 'production');
        $loud = new WeeklyDigest($this->figures(failed: 3), 'production');

        $this->assertFalse($quiet->figures->needsAttention());
        $this->assertTrue($loud->figures->needsAttention());

        // In the subject, not only in the body: the list view is where the
        // decision to open it gets made.
        $this->assertStringNotContainsString('⚠', $quiet->envelope()->subject);
        $this->assertStringContainsString('⚠', $loud->envelope()->subject);
    }

    /**
     * A model missing from the price table is recorded with a null cost, which
     * is not the same fact as free. If the digest ignored it, the money figures
     * would quietly under-report and the table would go unfixed.
     */
    /**
     * The one dated item in the whole application, and the only mechanism that
     * reaches a person *before* the date rather than after it.
     *
     * `UsagePricesTest` is the backstop and fires on the first run past
     * 2026-10-01 — by which point free-form replies have already been metered at
     * zero for however long nobody ran the suite. The price cannot be written
     * ahead of the day (it would overstate every month until then), so what is
     * left is making sure somebody is standing there when it arrives: three
     * Mondays running, then an alarm.
     */
    public function test_the_digest_counts_down_to_the_service_price_and_then_alarms(): void
    {
        $ahead = $this->render($this->figures(serviceRepricingDays: 23));

        $this->assertStringContainsString('Faltam 23 dia(s)', $ahead);
        $this->assertStringContainsString('01/10/2026', $ahead);

        // Before the date a zero is correct, so it is a reminder and not a
        // reason to mark the week.
        $this->assertFalse($this->figures(serviceRepricingDays: 23)->needsAttention());

        $past = $this->render($this->figures(serviceRepricingDays: -3));

        $this->assertStringContainsString('medidas a zero', $past);
        $this->assertTrue($this->figures(serviceRepricingDays: -3)->needsAttention());

        // Nothing to say once the table has been updated.
        $this->assertStringNotContainsString(
            'mensagens de atendimento',
            $this->render($this->figures()),
        );
    }

    public function test_an_unpriced_event_counts_as_something_to_look_at(): void
    {
        $this->assertTrue($this->figures(unpriced: 1)->needsAttention());
    }

    /**
     * The render is never exercised by `Mail::fake()`, so a broken Blade would
     * pass every assertion above.
     */
    public function test_the_digest_renders(): void
    {
        $body = (new WeeklyDigest($this->figures(), 'production'))->render();

        $this->assertStringContainsString('Uso e custo', $body);
        $this->assertStringContainsString('US$ 12,40', $body);
        $this->assertStringContainsString('R$ 2,10', $body);

        // Dollars and reais on one line, never one number: 12.40 + 2.10.
        $this->assertStringNotContainsString('14,50', $body);
    }

    /**
     * The figures come from the real service against the real database, so the
     * cross-tenant reads are exercised as they run in production — through
     * `SupportConsoleService` and its SECURITY DEFINER functions, with no tenant
     * set, exactly as the scheduler runs it.
     */
    public function test_it_counts_every_organization_without_entering_one(): void
    {
        // One at a time, leaving the tenant between: the factory enters the
        // organization it just created, and the policy on `organizations`
        // refuses a row belonging to anybody else while it is in there.
        $this->organization();
        $this->organization();

        $figures = app(WeeklyDigestService::class)->figures(now()->subWeek(), now());

        $this->assertGreaterThanOrEqual(2, $figures->organizations);
    }

    public function test_it_counts_a_support_visit_once_however_many_pages_it_touched(): void
    {
        $organization = $this->organization();
        $agent = User::factory()->create(['organization_id' => $organization->id]);

        $visit = (string) Str::uuid();

        foreach (['enter', 'request', 'request', 'exit'] as $action) {
            SuperadminAuditLog::create([
                'user_id' => $agent->id,
                'actor_email' => 'suporte@akop.pro',
                'organization_id' => $organization->id,
                'organization_name' => $organization->name,
                'visit_id' => $visit,
                'action' => $action,
                'method' => 'GET',
                'path' => '/clientes',
                'status' => 200,
            ]);
        }

        $figures = app(WeeklyDigestService::class)->figures(now()->subWeek(), now());

        $this->assertSame(1, $figures->supportVisits);
        $this->assertSame(0, $figures->supportVisitsWithWrites);
    }

    // ------------------------------------------------------------ AI models

    /**
     * Summed across organizations, read through the same function the console
     * uses, with no tenant entered — and every AI feature listed, the idle ones
     * at zero, because an absent row reads as a feature that no longer exists.
     */
    public function test_each_ai_feature_is_listed_with_its_configured_model_and_the_weeks_calls(): void
    {
        config(['services.pending_request.model' => 'claude-haiku-5-5', 'services.pending_request.effort' => 'low']);

        $first = $this->organization();
        $second = $this->organization();

        $this->usage($first, UsageFeature::PendingRequest, 1_200);
        $this->usage($second, UsageFeature::PendingRequest, 800);
        $this->usage($second, UsageFeature::PendingRequest, null);
        $this->usage($second, UsageFeature::PendingRequest, 5_000, now()->subWeeks(2));
        $this->usage($first, UsageFeature::AssistantReply, 35_000, currency: 'BRL');

        $features = collect(app(WeeklyDigestService::class)->figures(now()->subWeek(), now())->aiFeatures)
            ->keyBy(fn (AiFeatureWeek $ai) => $ai->feature->value);

        $scan = $features['pending_request'];
        $this->assertSame(['claude-haiku-5-5', 'low', 3, 2_000, 1], [$scan->model, $scan->effort, $scan->calls, $scan->costMicros, $scan->unpriced]);

        $this->assertSame(0, $features['recommendation']->calls);
        $this->assertSame(config('services.assistant.model'), $features['assistant_intent']->model);

        // A WhatsApp send has no model and is not an AI row.
        $this->assertArrayNotHasKey('assistant_reply', $features->all());
    }

    // ------------------------------------------------------------ the scan

    /**
     * Whole days before the digest's own day: last Monday through Sunday for a
     * Monday 07:00 run. Today's scans wait for next week rather than being
     * counted in both.
     */
    public function test_the_scan_section_reads_the_whole_days_before_the_digest(): void
    {
        $this->travelTo(Carbon::parse('2026-11-09 07:00:00'));

        $this->tally('2026-11-02', proposed: 4, kept: 3);
        $this->tally('2026-11-08', proposed: 2, kept: 2);
        $this->tally('2026-11-09', proposed: 9, kept: 0);
        $this->tally('2026-11-01', proposed: 9, kept: 0);

        $figures = app(WeeklyDigestService::class)->figures(now()->subWeek(), now());

        $this->assertSame('2026-11-02', $figures->scanFrom->toDateString());
        $this->assertCount(1, $figures->scanTallies);
        $this->assertSame([6, 5, 2], [
            $figures->scanTallies[0]->proposed['highlights'],
            $figures->scanTallies[0]->kept['highlights'],
            $figures->scanTallies[0]->scans,
        ]);
    }

    /**
     * Calls the meter saw that never reached PHP's checks — a refusal or a
     * reply that was not JSON. `decode()` throws before the tally is written,
     * so the gap is exactly those.
     */
    public function test_scan_calls_the_tally_never_saw_are_named(): void
    {
        $this->travelTo(Carbon::parse('2026-11-09 07:00:00'));

        $organization = $this->organization();
        $this->usage($organization, UsageFeature::PendingRequest, 900, now()->subDays(2));
        $this->usage($organization, UsageFeature::PendingRequest, 900, now()->subDays(2));
        $this->usage($organization, UsageFeature::PendingRequest, 900, now()->subDays(2));
        $this->tally('2026-11-07', proposed: 1, kept: 1);

        $figures = app(WeeklyDigestService::class)->figures(now()->subWeek(), now());

        $this->assertSame(3, $figures->scanCalls);
        $this->assertSame(2, $figures->unreadScans());
        $this->assertStringContainsString('Respostas que não puderam ser lidas', $this->render($figures));
    }

    public function test_losing_quotes_marks_the_week_once_there_is_enough_to_judge(): void
    {
        $this->assertTrue($this->scanFigures(proposed: 20, kept: 12)->needsAttention());
        $this->assertFalse($this->scanFigures(proposed: 20, kept: 14)->needsAttention());

        // Too few to judge: one bad scan would move the ratio by tens of points.
        $this->assertFalse($this->scanFigures(proposed: 19, kept: 0)->needsAttention());
    }

    /**
     * A setting the owner already moved away from is history. Judging it
     * would keep the week marked after the fix that answered it.
     */
    public function test_only_the_configured_setting_is_judged(): void
    {
        $figures = $this->scanFigures(proposed: 30, kept: 3, effort: 'low', configuredEffort: 'medium');

        $this->assertFalse($figures->needsAttention());
        $this->assertStringContainsString('configuração anterior', $this->render($figures));
    }

    public function test_the_alarm_says_what_to_change(): void
    {
        $body = $this->render($this->scanFigures(proposed: 20, kept: 10));

        $this->assertStringContainsString('A varredura está perdendo destaques', $body);
        $this->assertStringContainsString('50%', $body);
        $this->assertStringContainsString('PENDING_REQUEST_AI_EFFORT', $body);
        $this->assertStringContainsString('10 / 20', $body);
    }

    public function test_the_ai_sections_render(): void
    {
        $body = $this->render(new WeeklyFigures(
            ...$this->baseArguments(),
            aiFeatures: [new AiFeatureWeek(UsageFeature::AssistantIntent, 'claude-haiku-5-5', 'low', 41, 61_500, 2)],
        ));

        $this->assertStringContainsString('Modelos de IA', $body);
        $this->assertStringContainsString('claude-haiku-5-5', $body);
        $this->assertStringContainsString('esforço low', $body);
        $this->assertStringContainsString('41 chamadas', $body);
        $this->assertStringContainsString('2 sem preço', $body);
    }

    public function test_show_prints_the_new_tables(): void
    {
        $this->artisan('akop:weekly-digest --show')
            ->expectsOutputToContain('Varredura')
            ->assertSuccessful();
    }

    /**
     * Same shape as `SupportConsoleTest::organizationNamed()`: the factory
     * leaves itself inside the organization it created, and a digest asserted
     * from inside a tenant would be passing for the wrong reason.
     */
    private function organization(): Organization
    {
        $organization = Organization::factory()->create();

        Tenancy::forget();

        return $organization;
    }

    private function usage(Organization $organization, UsageFeature $feature, ?int $costMicros, ?\DateTimeInterface $at = null, string $currency = 'USD'): void
    {
        Tenancy::useId($organization->id);

        UsageEvent::create([
            'organization_id' => $organization->id,
            'feature' => $feature,
            'kind' => $feature->kind(),
            'payer' => $feature->payer(),
            'cost_micros' => $costMicros,
            'currency' => $currency,
            'price_version' => 'test-prices',
            'occurred_at' => $at ?? now()->subDay(),
        ]);

        Tenancy::forget();
    }

    private function tally(string $day, int $proposed, int $kept, string $model = 'claude-haiku-5-5', string $effort = 'low'): void
    {
        DB::table('scan_tallies')->insert([
            'day' => $day, 'model' => $model, 'effort' => $effort,
            'scans' => 1, 'customer_scans' => 1,
            'highlights_proposed' => $proposed, 'highlights_kept' => $kept,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function scanFigures(int $proposed, int $kept, string $effort = 'low', string $configuredEffort = 'low'): WeeklyFigures
    {
        return new WeeklyFigures(
            ...$this->baseArguments(),
            scanTallies: [new ScanTally('claude-haiku-5-5', $effort, 10, 10,
                ['pending' => 0, 'promises' => 0, 'highlights' => $proposed],
                ['pending' => 0, 'promises' => 0, 'highlights' => $kept],
            )],
            scanFrom: now()->subWeek()->startOfDay(),
            scanTo: now()->startOfDay(),
            scanCalls: 10,
            scanModel: 'claude-haiku-5-5',
            scanEffort: $configuredEffort,
        );
    }

    private function render(WeeklyFigures $figures): string
    {
        return (new WeeklyDigest($figures, 'production'))->render();
    }

    private function figures(int $failed = 0, int $unpriced = 0, ?int $serviceRepricingDays = null): WeeklyFigures
    {
        return new WeeklyFigures(...$this->baseArguments($failed, $unpriced, $serviceRepricingDays));
    }

    /**
     * @return array<string, mixed>
     */
    private function baseArguments(int $failed = 0, int $unpriced = 0, ?int $serviceRepricingDays = null): array
    {
        return [
            'from' => now()->subWeek(),
            'to' => now(),
            'akopCost' => ['USD' => 12_400_000, 'BRL' => 2_100_000],
            'orgCost' => ['BRL' => 3_100_000],
            'events' => 42,
            'unpriced' => $unpriced,
            'organizations' => 7,
            'activeOrganizations' => 5,
            'newOrganizations' => 1,
            'supportVisits' => 2,
            'supportVisitsWithWrites' => 1,
            'failedJobsThisWeek' => $failed,
            'failedJobsTotal' => $failed,
            'blockingDuplicates' => 0,
            'splitDuplicates' => 0,
            'sellerDuplicates' => 0,
            'serviceRepricingDays' => $serviceRepricingDays,
        ];
    }
}
