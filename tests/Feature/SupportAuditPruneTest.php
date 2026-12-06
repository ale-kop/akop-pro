<?php

namespace Tests\Feature;

use App\Enums\SupportAction;
use App\Models\Organization;
use App\Models\SuperadminAuditLog;
use App\Models\User;
use App\Services\SupportAuditService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Retention on AKOP Pro's own support record.
 *
 * The log is append-only and grows with every visit, so it needed an end. What
 * these tests hold is that forgetting is done **by visit** — the unit the rest
 * of the feature is built on — and that a mistyped retention cannot quietly
 * erase the record.
 */
class SupportAuditPruneTest extends TestCase
{
    use RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'akop.superadmin_domains' => ['akop.pro'],
            'akop.audit_retention_months' => 24,
            'akop.audit_retention_floor_months' => 6,
        ]);
    }

    public function test_a_visit_older_than_the_window_is_forgotten(): void
    {
        $this->visit(startedAt: now()->subMonths(30), events: 4);

        $this->assertSame(4, SuperadminAuditLog::count());

        $forgotten = app(SupportAuditService::class)->prune(now()->subMonths(24));

        $this->assertSame(1, $forgotten);
        $this->assertSame(0, SuperadminAuditLog::count());
    }

    /**
     * **The one that matters.**
     *
     * A visit that began before the cutoff and ended after it must survive
     * whole. Cut per row, it loses its `enter` line — and `Visit` reads the
     * actor, the organization and the start from `events->first()`, so what is
     * left does not read as a partial visit. It reads as a *different* visit,
     * started by whoever acted next, at the wrong time. A record that
     * misattributes is worse than one that forgot.
     *
     * Rewriting `prune()` to filter on each row's own `created_at` turns this
     * red and leaves every other test in the file green.
     */
    public function test_a_visit_straddling_the_cutoff_survives_whole(): void
    {
        // Enters two days before the cutoff, leaves two days after it.
        $visitId = $this->visit(startedAt: now()->subMonths(24)->subDays(2), events: 4, spanDays: 4);

        app(SupportAuditService::class)->prune(now()->subMonths(24));

        $this->assertSame(4, SuperadminAuditLog::where('visit_id', $visitId)->count());
        $this->assertTrue(
            SuperadminAuditLog::where('visit_id', $visitId)->where('action', SupportAction::Enter)->exists(),
            'The visit lost the line that says who started it and when.',
        );
    }

    public function test_a_visit_inside_the_window_is_untouched(): void
    {
        $this->visit(startedAt: now()->subMonths(3), events: 3);

        $forgotten = app(SupportAuditService::class)->prune(now()->subMonths(24));

        $this->assertSame(0, $forgotten);
        $this->assertSame(3, SuperadminAuditLog::count());
    }

    public function test_it_forgets_only_the_visits_past_the_window(): void
    {
        $old = $this->visit(startedAt: now()->subMonths(30), events: 2);
        $recent = $this->visit(startedAt: now()->subMonths(2), events: 2);

        $this->assertSame(1, app(SupportAuditService::class)->prune(now()->subMonths(24)));

        $this->assertSame(0, SuperadminAuditLog::where('visit_id', $old)->count());
        $this->assertSame(2, SuperadminAuditLog::where('visit_id', $recent)->count());
    }

    public function test_the_command_forgets_what_the_configured_window_says(): void
    {
        $this->visit(startedAt: now()->subMonths(30), events: 3);
        $this->visit(startedAt: now()->subMonths(10), events: 3);

        $this->artisan('superadmin:prune-audit-log')
            ->assertSuccessful();

        $this->assertSame(3, SuperadminAuditLog::count());
    }

    /**
     * A retention below the floor is a typo, not a policy — and it is the one
     * mistake here with no symptom afterwards: the command would report a large
     * number cheerfully and leave a record that reads like a quiet quarter.
     */
    public function test_the_command_refuses_a_retention_below_the_floor(): void
    {
        $this->visit(startedAt: now()->subMonths(10), events: 3);

        $this->artisan('superadmin:prune-audit-log', ['--months' => 2])
            ->assertFailed();

        $this->assertSame(3, SuperadminAuditLog::count());

        // And the same number set in config, not passed on the command line —
        // a guard that only checked the option would miss the way this is
        // actually configured.
        config(['akop.audit_retention_months' => 2]);

        $this->artisan('superadmin:prune-audit-log')->assertFailed();

        $this->assertSame(3, SuperadminAuditLog::count());
    }

    public function test_pretend_deletes_nothing(): void
    {
        $this->visit(startedAt: now()->subMonths(30), events: 3);

        $this->artisan('superadmin:prune-audit-log', ['--pretend' => true])->assertSuccessful();

        $this->assertSame(3, SuperadminAuditLog::count());
    }

    /**
     * The totals on the screen count what is left, so after a purge they shrink
     * with nothing to explain why — and a forgotten period becomes
     * indistinguishable from a period nobody visited. The window is the
     * difference, and only the page can state it.
     */
    public function test_the_screen_states_the_retention_window(): void
    {
        $this->actingAs($this->superadmin());

        $this->get(route('superadmin.audit'))
            ->assertOk()
            ->assertSee('Registro mantido por 24 meses')
            ->assertSee(now()->subMonths(24)->startOfDay()->format('d/m/Y'));
    }

    // ---------------------------------------------------------------- fixtures

    /**
     * A visit's worth of lines, written straight into the table rather than
     * driven through the console: this is about the shape of the record over
     * years, and `SupportAuditScreenTest` already covers it being written
     * correctly in the first place.
     *
     * @return string the visit id
     */
    private function visit(Carbon $startedAt, int $events, int $spanDays = 0): string
    {
        $visitId = (string) Str::uuid();
        $agent = $this->superadmin('ana'.Str::random(6).'@akop.pro');
        $organization = Organization::factory()->create(['name' => 'Valdez Comercial']);

        $actions = [SupportAction::Enter, SupportAction::AllowWrites, SupportAction::Request, SupportAction::Exit];

        foreach (range(0, $events - 1) as $index) {
            $row = new SuperadminAuditLog([
                'user_id' => $agent->id,
                'actor_email' => $agent->email,
                'organization_id' => $organization->id,
                'organization_name' => $organization->name,
                'visit_id' => $visitId,
                'action' => $actions[min($index, count($actions) - 1)],
            ]);

            // Setting it makes it dirty, and Eloquent leaves a dirty
            // `created_at` alone instead of stamping now() over it.
            $row->created_at = $events > 1
                ? $startedAt->copy()->addDays($spanDays * $index / ($events - 1))
                : $startedAt->copy();

            $row->save();
        }

        return $visitId;
    }

    private function superadmin(string $email = 'ana@akop.pro'): User
    {
        return User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'email' => $email,
            'is_superadmin' => true,
        ]);
    }
}
