<?php

namespace Tests\Feature;

use App\Console\Commands\ReportAgendaDuplicates;
use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Mail\AgendaDuplicatesFound;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use App\Services\DashboardOverviewService;
use App\Support\Assistant\Horizon;
use App\Support\Tenancy;
use App\View\Components\Customers\Agenda;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The Monday question: "o assistente leu isto de novo e achou que já estava na
 * agenda — estava?"
 *
 * The flag it reports on exists because the alternative was worse. Dropping a
 * reading the scan believed it had seen before trades a visible mistake — a
 * second line somebody deletes in a second — for an invisible one, a customer's
 * request gone with no row and nothing to notice. The row is written either
 * way; what the flag buys is that it stays off the read-outs where repetition
 * is noise, and this is what stops the question sitting there unasked.
 */
class AgendaDuplicateReportTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_it_asks_the_salesperson_about_the_week_s_repeats(): void
    {
        Mail::fake();

        $seller = $this->seller();
        $customer = $this->customer($seller, 'Marcos Silva');

        $original = $this->entry($customer, 'Executar a instalação no galpão');
        $this->entry($customer, 'Realizar a instalação no galpão', $original);

        Tenancy::forget();

        $this->artisan('assistant:duplicate-report')->assertSuccessful();

        Mail::assertQueued(
            AgendaDuplicatesFound::class,
            fn (AgendaDuplicatesFound $mail) => $mail->hasTo($seller->email)
                && $mail->rows[0]['title'] === 'Realizar a instalação no galpão'
                && $mail->rows[0]['repeats'] === 'Executar a instalação no galpão'
                && $mail->rows[0]['customer'] === 'Marcos Silva',
        );
    }

    /**
     * A weekly "0 repetições" teaches its reader to filter it, and the
     * thirty-first one — the one that says 3 — is filtered with the rest. Same
     * shape as `akop:phone-duplicates --mail` and `whatsapp:check-tokens`.
     */
    public function test_a_week_with_nothing_to_ask_sends_nothing(): void
    {
        Mail::fake();

        $seller = $this->seller();
        $customer = $this->customer($seller, 'Marcos Silva');

        $this->entry($customer, 'Enviar a proposta revisada');

        Tenancy::forget();

        $this->artisan('assistant:duplicate-report')->assertSuccessful();

        Mail::assertNothingQueued();
    }

    /**
     * Ticking it off answers the question in the way that matters, and asking
     * afterwards is asking somebody to review work they finished.
     */
    public function test_a_flagged_entry_that_was_completed_is_not_asked_about(): void
    {
        Mail::fake();

        $seller = $this->seller();
        $customer = $this->customer($seller, 'Marcos Silva');

        $original = $this->entry($customer, 'Executar a instalação no galpão');
        $this->entry($customer, 'Realizar a instalação no galpão', $original)->update(['done' => true]);

        Tenancy::forget();

        $this->artisan('assistant:duplicate-report')->assertSuccessful();

        Mail::assertNothingQueued();
    }

    /**
     * The report reaches back one week and no further.
     *
     * Not "everything still unanswered": a flag nobody acted on would otherwise
     * come back every Monday for as long as it stood, which is how a report
     * stops being opened. Nothing is lost by leaving it out — the row is on the
     * customer's screen either way, saying the same thing.
     */
    public function test_it_does_not_reach_past_its_own_window(): void
    {
        Mail::fake();

        $seller = $this->seller();
        $customer = $this->customer($seller, 'Marcos Silva');

        $original = $this->entry($customer, 'Executar a instalação no galpão');

        $stale = $this->entry($customer, 'Realizar a instalação no galpão', $original);

        // Through the query builder: `created_at` is deliberately not fillable,
        // so `update()` on the model would drop it silently and this test would
        // pass by asserting nothing.
        AgendaEntry::where('id', $stale->id)
            ->update(['created_at' => now()->subDays(ReportAgendaDuplicates::REPORT_DAYS + 1)]);

        Tenancy::forget();

        $this->artisan('assistant:duplicate-report')->assertSuccessful();

        Mail::assertNothingQueued();
    }

    /**
     * The case most worth naming, not least worth it: the entry this restates
     * has been thrown away, so the flagged row is the only copy left — and it
     * is being kept off the digest by a pointer to something that no longer
     * exists.
     */
    public function test_it_still_asks_when_the_original_was_thrown_away(): void
    {
        Mail::fake();

        $seller = $this->seller();
        $customer = $this->customer($seller, 'Marcos Silva');

        $original = $this->entry($customer, 'Executar a instalação no galpão');
        $this->entry($customer, 'Realizar a instalação no galpão', $original);
        $original->delete();

        Tenancy::forget();

        $this->artisan('assistant:duplicate-report')->assertSuccessful();

        Mail::assertQueued(
            AgendaDuplicatesFound::class,
            fn (AgendaDuplicatesFound $mail) => $mail->rows[0]['repeats'] === 'Executar a instalação no galpão',
        );
    }

    /**
     * One salesperson is never asked about another's customers — and the loop
     * enters and leaves each tenant rather than carrying one across.
     */
    public function test_each_salesperson_is_asked_only_about_their_own(): void
    {
        Mail::fake();

        $mine = $this->seller();
        $theirs = $this->seller();

        $customer = $this->customer($theirs, 'Cliente de outra organização');
        $original = $this->entry($customer, 'Executar a instalação no galpão');
        $this->entry($customer, 'Realizar a instalação no galpão', $original);

        Tenancy::forget();

        $this->artisan('assistant:duplicate-report')->assertSuccessful();

        Mail::assertQueued(AgendaDuplicatesFound::class, fn ($mail) => $mail->hasTo($theirs->email));
        Mail::assertNotQueued(AgendaDuplicatesFound::class, fn ($mail) => $mail->hasTo($mine->email));

        // `set_config` is session-scoped and does not roll back, so a tenant
        // left standing is inherited by whatever the worker picks up next.
        $this->assertNull(Tenancy::current());
    }

    /**
     * An address nobody verified receives nothing, and this report is a nudge
     * rather than an alarm: the salesperson is skipped, the row stays on the
     * customer's screen either way.
     */
    public function test_a_salesperson_with_no_confirmed_address_is_skipped(): void
    {
        Mail::fake();

        $seller = $this->seller();
        $seller->forceFill(['email_verified_at' => null])->save();

        $customer = $this->customer($seller, 'Cliente');
        $original = $this->entry($customer, 'Executar a instalação no galpão');
        $this->entry($customer, 'Realizar a instalação no galpão', $original);

        Tenancy::forget();

        $this->artisan('assistant:duplicate-report')->assertSuccessful();

        Mail::assertNothingQueued();
    }

    /**
     * What the flag is actually for — and the half that had no test.
     *
     * The row is written and kept; what it must not do is appear a second time
     * on the surfaces that answer "what does today ask of me". The digest reads
     * `todayAgenda()`, the calendar reads its own query, and the dashboard
     * reads `agendaWithin()` — all three drop it, and the customer's own panel
     * does not, because that is the one screen where the question can be
     * answered.
     */
    public function test_a_flagged_entry_stays_off_the_read_outs_and_on_the_customer_s_screen(): void
    {
        $seller = $this->seller();
        $customer = $this->customer($seller, 'Marcos Silva');

        $original = $this->entry($customer, 'Executar a instalação no galpão');
        $flagged = $this->entry($customer, 'Realizar a instalação no galpão', $original);

        AgendaEntry::whereKey([$original->id, $flagged->id])->update(['due_date' => now()]);

        $today = app(DashboardOverviewService::class)->todayAgenda($seller->fresh());

        $this->assertSame([$original->id], $today->pluck('id')->all());

        $week = app(DashboardOverviewService::class)
            ->agendaWithin($seller->fresh(), Horizon::read('semana'));

        $this->assertSame([$original->id], $week['items']->pluck('id')->all());

        // The calendar, through the screen rather than the service, because
        // that is where a repeated line would actually be read.
        $this->actingAs($seller->fresh());

        $calendar = $this->get(route('calendar.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Executar a instalação no galpão', $calendar);
        $this->assertStringNotContainsString('Realizar a instalação no galpão', $calendar);

        // And the panel shows both, which is what makes the flag a question
        // rather than the silent suppression it replaced.
        $panel = Agenda::query($customer)->pluck('id')->all();

        $this->assertContains($flagged->id, $panel);
        $this->assertContains($original->id, $panel);
    }

    public function test_the_dry_run_sends_nothing(): void
    {
        Mail::fake();

        $seller = $this->seller();
        $customer = $this->customer($seller, 'Marcos Silva');

        $original = $this->entry($customer, 'Executar a instalação no galpão');
        $this->entry($customer, 'Realizar a instalação no galpão', $original);

        Tenancy::forget();

        $this->artisan('assistant:duplicate-report --dry-run')
            ->expectsOutputToContain('Realizar a instalação no galpão')
            ->assertSuccessful();

        Mail::assertNothingQueued();
    }

    private function seller(): User
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
        ]);

        Tenancy::useId($user->organization_id);

        return $user;
    }

    private function customer(User $seller, string $name): Customer
    {
        Tenancy::useId($seller->organization_id);

        return Customer::create([
            'name' => $name,
            'assigned_to' => $seller->id,
            'created_by' => $seller->id,
        ]);
    }

    private function entry(Customer $customer, string $title, ?AgendaEntry $duplicateOf = null): AgendaEntry
    {
        Tenancy::useId($customer->organization_id);

        return $customer->agendaEntries()->create([
            'kind' => AgendaEntryKind::Task,
            'title' => $title,
            'due_date' => now()->addDays(2),
            'source' => AgendaEntrySource::Auto,
            'duplicate_of_id' => $duplicateOf?->getKey(),
        ]);
    }
}
