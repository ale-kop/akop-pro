<?php

namespace Tests\Feature;

use App\Enums\MissingTenantAction;
use App\Exceptions\MissingTenantException;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use App\Support\WithoutTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Tenancy has one failure mode and it makes no noise: with no organization
 * entered, `app.organization_id` is empty, no policy matches, and every query
 * comes back with zero rows. A `find()` reads as "the row was deleted", an
 * `update()` reads as "saved", and neither the log nor Flare has anything in it.
 *
 * The other tests exercise tenancy while testing something else. This class is
 * about the mechanism itself: that entering a tenant always leaves one behind
 * exactly as it found it, that a worker never starts a job inside the previous
 * one's organization, that forgetting to enter one throws instead of returning
 * nothing, and that the jobs which legitimately run without a tenant are
 * enumerable and say why.
 */
class TenancyContractTest extends TestCase
{
    use RefreshesTenantDatabase;

    /**
     * The jobs allowed to run with no organization entered, by
     * `Class::method`. Spelled out rather than counted so that adding one is a
     * deliberate edit to this list with a reason attached in the attribute —
     * the reasons are asserted non-empty below.
     */
    private const TENANT_FREE_JOB_METHODS = [
        'App\Jobs\BackfillStandingFacts::handle',
        'App\Jobs\ImportWhatsAppBusinessAppData::failed',
        'App\Jobs\ProcessWhatsAppWebhook::failed',
        'App\Jobs\ProcessWhatsAppWebhook::handle',
        'App\Jobs\SendOnboardingReply::failed',
        'App\Jobs\SendOnboardingReply::handle',
    ];

    // ── The runner ──────────────────────────────────────────────────────────

    public function test_it_puts_back_the_organization_it_found(): void
    {
        $outer = Organization::factory()->create();
        $inner = Organization::factory()->create();

        Tenancy::use($outer);

        Tenancy::runFor($inner->id, function () use ($inner) {
            $this->assertSame($inner->id, Tenancy::current()?->id);
        });

        $this->assertSame($outer->id, Tenancy::current()?->id);
    }

    /**
     * The reason `runFor` exists rather than `try/finally { forget(); }`.
     *
     * A job may run inline — the `sync` connection, or a chained command — and
     * on the way out a `forget()` clears the tenant its *caller* is still
     * standing in. Everything the caller writes afterwards is then refused by
     * the policy, silently, after the salesperson has already been told the work
     * is on its way. `HandleAssistantCommand` carried a defensive re-assert for
     * exactly this until the restore made it unnecessary.
     */
    public function test_a_nested_scope_does_not_clear_its_callers_tenant(): void
    {
        $outer = Organization::factory()->create();
        $inner = Organization::factory()->create();

        Tenancy::use($outer);

        Tenancy::runFor($inner->id, fn () => Tenancy::runFor($inner->id, fn () => null));

        $this->assertSame($outer->id, Tenancy::current()?->id);
    }

    public function test_it_puts_the_organization_back_when_the_callback_throws(): void
    {
        $outer = Organization::factory()->create();
        $inner = Organization::factory()->create();

        Tenancy::use($outer);

        try {
            Tenancy::runFor($inner->id, fn () => throw new RuntimeException('boom'));
        } catch (RuntimeException) {
            // The point is what is standing afterwards.
        }

        $this->assertSame($outer->id, Tenancy::current()?->id);
    }

    /**
     * Restoring "nothing" has to mean the database too, not just the container
     * binding: `set_config` is session-scoped and does not roll back, so a
     * tenant left in the connection is inherited by whatever runs next even
     * with `Tenancy::current()` reading null.
     */
    public function test_leaving_a_scope_that_started_without_a_tenant_clears_the_connection(): void
    {
        $organization = Organization::factory()->create();
        $customer = $this->customer($organization);

        Tenancy::forget();

        Tenancy::runFor($organization->id, fn () => null);

        $this->assertNull(Tenancy::current());
        $this->assertNull(Customer::withoutGlobalScopes()->find($customer->id));
    }

    // ── The guard ───────────────────────────────────────────────────────────

    public function test_a_tenant_table_read_without_an_organization_throws(): void
    {
        Tenancy::forget();

        $this->expectException(MissingTenantException::class);

        Customer::count();
    }

    /**
     * `users` is deliberately outside RLS (the README says why), and
     * authentication reads it before any tenant can exist. A guard that refused
     * it would refuse signing in.
     */
    public function test_the_tables_outside_rls_are_reachable_without_an_organization(): void
    {
        Tenancy::forget();

        $this->assertSame(0, User::count());
    }

    /**
     * The only way out, and deliberately the one already in use across the
     * codebase for reads that are global on purpose. A second opt-out would be
     * the one somebody reaches for to silence the guard rather than to say the
     * read is global.
     */
    public function test_dropping_the_scope_by_name_is_the_way_to_read_without_an_organization(): void
    {
        Tenancy::forget();

        $this->assertSame(0, Customer::withoutGlobalScope('organization')->count());
    }

    /**
     * Production reports instead of raising, and the query still runs — RLS
     * filters it to nothing, exactly as it did before the guard existed. The
     * customer sees what they saw yesterday; the difference is that somebody
     * now knows. Raising there would convert a quiet bug into an outage, which
     * is a worse trade than the silence it replaces.
     */
    public function test_production_reports_the_missing_tenant_instead_of_raising(): void
    {
        Exceptions::fake();
        Tenancy::forget();
        Tenancy::onMissingTenant(MissingTenantAction::Report);

        $this->assertSame(0, Customer::count());

        Exceptions::assertReported(MissingTenantException::class);
    }

    /**
     * The scope runs on every query. Without this, a loop over a thousand rows
     * with no tenant reports a thousand times and the alert becomes the outage.
     */
    public function test_it_reports_a_table_once_per_process(): void
    {
        Exceptions::fake();
        Tenancy::forget();
        Tenancy::onMissingTenant(MissingTenantAction::Report);

        Customer::count();
        Customer::count();
        Customer::count();

        Exceptions::assertReportedCount(1);
    }

    public function test_the_guard_can_be_turned_off_entirely(): void
    {
        Exceptions::fake();
        Tenancy::forget();
        Tenancy::onMissingTenant(MissingTenantAction::Ignore);

        $this->assertSame(0, Customer::count());

        Exceptions::assertNothingReported();
    }

    // ── Which of the two a process gets ─────────────────────────────────────

    /**
     * `artisan tinker` is production by environment and development by
     * audience, and the audience is what the split is about. Reporting there
     * spends the production concession — "raising would turn a quiet bug into a
     * 500" — on a process with no customer at the far end, and pays for it
     * twice: the person at the prompt reads an empty collection as the state of
     * the database, and Flare files the session as a product error. Flare
     * 9251216 is that, twice in one command.
     */
    public function test_tinker_raises_even_in_production(): void
    {
        $this->assertSame(
            MissingTenantAction::Throw,
            $this->actionFor('production', ['artisan', 'tinker', '--execute=Customer::count();']),
        );
    }

    /**
     * The line the concession is drawn at. A worker, the scheduler and a web
     * request all have somebody waiting on the far end of the work, so raising
     * costs them the job rather than a re-typed line — `forProcess()` reads the
     * command and not `runningInConsole()`, which would have swept these in.
     *
     * @param  list<string>  $argv
     */
    #[DataProvider('processesWithSomebodyWaiting')]
    public function test_production_still_reports_for_everything_else(array $argv): void
    {
        $this->assertSame(MissingTenantAction::Report, $this->actionFor('production', $argv));
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function processesWithSomebodyWaiting(): array
    {
        return [
            'the queue worker' => [['artisan', 'queue:work', '--queue=default']],
            'the scheduler' => [['artisan', 'schedule:run']],
            'a support command' => [['artisan', 'akop:weekly-digest']],
        ];
    }

    /**
     * Outside production the audience is a developer whatever the process is,
     * so the command never enters into it.
     */
    public function test_everything_raises_outside_production(): void
    {
        $this->assertSame(MissingTenantAction::Throw, $this->actionFor('local', ['artisan', 'queue:work']));
        $this->assertSame(MissingTenantAction::Throw, $this->actionFor('testing', ['artisan', 'tinker']));
    }

    /**
     * `runningConsoleCommand()` reads `$_SERVER['argv']` directly, so the
     * process's own argv is what has to be swapped — and put back, since the
     * test runner is reading the same array.
     *
     * @param  list<string>  $argv
     */
    private function actionFor(string $environment, array $argv): MissingTenantAction
    {
        $previousEnvironment = $this->app['env'];
        $previousArgv = $_SERVER['argv'];

        $this->app['env'] = $environment;
        $_SERVER['argv'] = $argv;

        try {
            return MissingTenantAction::forProcess($this->app);
        } finally {
            $this->app['env'] = $previousEnvironment;
            $_SERVER['argv'] = $previousArgv;
        }
    }

    // ── The worker ──────────────────────────────────────────────────────────

    /**
     * The net under a job that returns by a path nobody wrote a `finally` for.
     * `Looping` and not `after`/`failing`: those fire around a job, and under
     * `sync` a job runs nested inside its caller's tenant.
     */
    public function test_the_worker_does_not_start_a_job_inside_the_previous_tenant(): void
    {
        $organization = Organization::factory()->create();
        $customer = $this->customer($organization);

        Tenancy::use($organization);

        Event::dispatch(new Looping('redis', 'default'));

        $this->assertNull(Tenancy::current());
        $this->assertNull(Customer::withoutGlobalScopes()->find($customer->id));
    }

    // ── The jobs ────────────────────────────────────────────────────────────

    /**
     * Both doors, not just `handle()`.
     *
     * Job middleware would have been the obvious way to remove the repetition
     * and it cannot do this one: `CallQueuedHandler::failed()` calls
     * `$command->failed($e)` directly, outside `dispatchThroughMiddleware()`.
     * Marking a record failed is an UPDATE, filtered by the policy like
     * everything else, so a `failed()` with no tenant matches zero rows and
     * leaves the record on `processing` with nothing raised anywhere.
     */
    public function test_every_job_enters_a_tenant_or_says_why_not(): void
    {
        foreach ($this->jobMethods() as $name => $method) {
            $entersTenant = str_contains($this->source($method), 'Tenancy::runFor(');
            $excused = $method->getAttributes(WithoutTenant::class) !== [];

            $this->assertTrue(
                $entersTenant || $excused,
                "{$name}() neither enters a tenant with Tenancy::runFor() nor carries #[WithoutTenant]. "
                .'Without one of the two its queries are filtered to nothing and report no error.',
            );
        }
    }

    /**
     * The excused set, spelled out. An absence is not reviewable; a list is.
     */
    public function test_the_jobs_running_without_a_tenant_are_the_ones_meant_to_be(): void
    {
        $excused = [];

        foreach ($this->jobMethods() as $name => $method) {
            foreach ($method->getAttributes(WithoutTenant::class) as $attribute) {
                $excused[] = $name;

                $this->assertNotSame(
                    '',
                    trim($attribute->newInstance()->reason),
                    "{$name}() is excused from entering a tenant without saying why.",
                );
            }
        }

        sort($excused);

        $this->assertSame(self::TENANT_FREE_JOB_METHODS, $excused);
    }

    /**
     * One idiom, so that the shape `runFor` replaced cannot come back a job at a
     * time. A bare `useId()` in a job is an entry whose exit is somebody's
     * `finally` — which is the thing that gets forgotten, and worse, the thing
     * that clears a caller's tenant when it is not.
     */
    public function test_no_job_enters_a_tenant_without_a_guaranteed_exit(): void
    {
        foreach ($this->jobMethods(allMethods: true) as $name => $method) {
            $source = $this->source($method);

            $this->assertStringNotContainsString(
                'Tenancy::useId(',
                $source,
                "{$name}() enters a tenant with useId(). In a job the entry and the exit are one decision: use Tenancy::runFor().",
            );

            $this->assertStringNotContainsString(
                'Tenancy::forget(',
                $source,
                "{$name}() clears the tenant by hand. Tenancy::runFor() restores what it found, which is what nesting needs.",
            );
        }
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * @return array<string, ReflectionMethod>
     */
    private function jobMethods(bool $allMethods = false): array
    {
        $found = [];

        foreach (glob(app_path('Jobs/*.php')) as $file) {
            $class = 'App\\Jobs\\'.basename($file, '.php');
            $reflection = new ReflectionClass($class);

            if (! $reflection->implementsInterface(ShouldQueue::class)) {
                continue;
            }

            $methods = $allMethods
                ? $reflection->getMethods()
                : array_filter(
                    $reflection->getMethods(),
                    fn (ReflectionMethod $m) => in_array($m->getName(), ['handle', 'failed'], true),
                );

            foreach ($methods as $method) {
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }

                $found[$class.'::'.$method->getName()] = $method;
            }
        }

        $this->assertNotEmpty($found, 'No queued jobs were found — the scan is looking in the wrong place.');

        return $found;
    }

    private function source(ReflectionMethod $method): string
    {
        $lines = file($method->getFileName());

        return implode('', array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        ));
    }

    private function customer(Organization $organization): Customer
    {
        return Tenancy::runFor($organization->id, fn () => Customer::create([
            'name' => 'Maria Souza',
            'created_by' => User::factory()->create(['organization_id' => $organization->id])->id,
        ]));
    }
}
