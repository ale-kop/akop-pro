<?php

namespace Tests\Feature;

use App\Mail\PhoneDuplicatesFound;
use App\Support\PhoneDuplicates;
use App\Support\TenantDatabase;
use App\Support\WhatsApp\PhoneNumber;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The audit exists to be believed when it says "none", and that is exactly the
 * answer nobody can check by reading it. A typo in the folding rule, or a query
 * the tenant scope quietly narrowed, reports a clean database in the same words
 * as a genuinely clean one — and what it feeds is the decision to run a
 * migration against live data.
 *
 * **The fixtures are written and removed on the owner connection by hand**, and
 * both halves of that are forced:
 *
 * - *Written* there because that is where the command reads. It reads there
 *   deliberately — RLS would otherwise show it a single organization and let it
 *   call the whole database clean by hiding the rest — and a second connection
 *   cannot see rows still uncommitted on the first. Fixtures made the ordinary
 *   way are invisible to the very query under test, which then passes by
 *   finding nothing at all.
 * - *Removed* by hand because `RefreshDatabase` does not wrap this connection.
 *   Adding it to `$connectionsToTransact` looks like it should be enough and is
 *   not: `transactionLevel()` stays 0 on both connections in that arrangement,
 *   so the rows commit and leak into every test that runs afterwards. An
 *   explicit `tearDown` is the honest version of what that property promises.
 */
class PhoneDuplicateAuditTest extends TestCase
{
    use RefreshesTenantDatabase;

    /**
     * @var array<int, int>
     */
    private array $organizationIds = [];

    /**
     * The audit answers about the whole database, so a test asserting its exit
     * code has to own every row it reads — one customer left behind by anything
     * else makes "clean" or "blocked" a statement about that row instead of
     * about the fixtures. Seeded demo data on a developer's machine is enough
     * to do it, which is how this surfaced.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->owner()->table('customers')->whereNotNull('whatsapp_number')->delete();
    }

    protected function tearDown(): void
    {
        if ($this->organizationIds !== []) {
            $this->owner()->table('customers')->whereIn('organization_id', $this->organizationIds)->delete();
            $this->owner()->table('organizations')->whereIn('id', $this->organizationIds)->delete();

            $this->organizationIds = [];
        }

        parent::tearDown();
    }

    /**
     * The pair that would abort `CREATE UNIQUE INDEX` and the one that would
     * not, reported apart — "is the migration safe" and "is the data whole" are
     * different questions, and one number for both answers neither.
     */
    public function test_it_separates_a_blocking_pair_from_a_split_line(): void
    {
        // The state this half of the report is about can only exist *before*
        // the unique index — which is when the command runs, since clearing the
        // way for that migration is its whole purpose. Afterwards the pair is
        // impossible by construction, so staging it means standing the index
        // down for the length of the test.
        $this->withoutTheUniqueIndex(function () {
            $organization = $this->organization();

            // Same spelling twice: the index would refuse to be created.
            $this->customer($organization, 'Maria Souza', '5520999998888');
            $this->customer($organization, 'Maria S.', '5520999998888');

            // One line, two spellings: different strings, so the index applies
            // cleanly — the records still need merging.
            $this->customer($organization, 'João Lima', '5520981234567');
            $this->customer($organization, 'João L.', '552081234567');

            // Neither, and it must appear in no list.
            $this->customer($organization, 'Ana Paula', '5520988887777');

            $this->artisan('akop:phone-duplicates')
                ->expectsOutputToContain('5520999998888')
                ->expectsOutputToContain('552081234567')
                ->doesntExpectOutputToContain('5520988887777')
                ->assertExitCode(1);
        });
    }

    /**
     * Stands the unique index down and puts back exactly what was there.
     *
     * The definition is read from `pg_indexes` rather than written out again:
     * a second copy of that DDL in a test is a copy that stops matching the
     * migration without anything failing, and what it would stop testing is the
     * index the application actually has.
     */
    private function withoutTheUniqueIndex(callable $callback): void
    {
        $name = 'customers_organization_id_whatsapp_number_unique';

        $definition = $this->owner()
            ->selectOne('select indexdef from pg_indexes where indexname = ?', [$name])
            ->indexdef;

        $this->owner()->statement("DROP INDEX {$name}");

        try {
            $callback();
        } finally {
            $this->owner()->table('customers')->whereNotNull('whatsapp_number')->delete();
            $this->owner()->statement($definition);
        }
    }

    /**
     * Without this the report is anonymous: three "none"s and a row count look
     * the same run against a laptop as against production, and that is not a
     * hypothetical — a development run of this command was pasted as the
     * production audit, and nothing in its output contradicted that reading.
     *
     * The connection's user is named for a second reason. `DB_MIGRATIONS_USERNAME`
     * absent means the connection quietly falls back to the application user,
     * which every policy applies to — the report would then be clean because
     * almost nothing was visible to it.
     */
    public function test_it_names_the_database_it_read(): void
    {
        $config = $this->owner()->getConfig();

        $this->artisan('akop:phone-duplicates')
            ->expectsOutputToContain($config['database'])
            ->expectsOutputToContain($config['username'])
            ->assertSuccessful();
    }

    public function test_it_reports_a_clean_database_as_clean(): void
    {
        $organization = $this->organization();

        $this->customer($organization, 'Maria Souza', '5520999998888');
        $this->customer($organization, 'João Lima', '5520981234567');

        $this->artisan('akop:phone-duplicates')->assertExitCode(0);
    }

    /**
     * A removed customer is not a duplicate: the index this clears the way for
     * excludes them too, so counting them would block a migration that would
     * have succeeded.
     */
    public function test_a_removed_customer_is_not_a_duplicate(): void
    {
        $organization = $this->organization();

        $this->customer($organization, 'Maria Souza', '5520999998888');
        $this->customer($organization, 'Maria S.', '5520999998888', deleted: true);

        $this->artisan('akop:phone-duplicates')->assertExitCode(0);
    }

    /**
     * Two organizations holding the same line are two customers, not a
     * duplicate — the index is per organization and so is the question. This is
     * also what would fail if the command were ever pointed at a connection
     * where RLS applies: it would see one of the two and report clean.
     */
    public function test_the_same_line_in_two_organizations_is_not_a_duplicate(): void
    {
        $this->customer($this->organization(), 'Maria Souza', '5520999998888');
        $this->customer($this->organization(), 'Maria Souza', '5520999998888');

        $this->artisan('akop:phone-duplicates')->assertExitCode(0);
    }

    /**
     * The command folds in SQL and the application folds in PHP. They are two
     * copies of one rule, and a disagreement is invisible in the direction that
     * matters: the audit reports a clean database and is believed.
     */
    #[DataProvider('spellings')]
    public function test_the_sql_folding_agrees_with_the_application(string $number): void
    {
        $folded = $this->owner()
            ->selectOne("select regexp_replace(?, '^55(\\d{2})9(\\d{8})$', '55\\1\\2') as folded", [$number])
            ->folded;

        $this->assertSame(PhoneNumber::variants($number)[0], $folded);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function spellings(): array
    {
        return [
            'mobile with the ninth digit' => ['5520981234567'],
            'mobile without it' => ['552081234567'],
            'landline, never folded' => ['552033334444'],
            'another area code' => ['5520999998888'],
            'outside Brazil, left alone' => ['12125550123'],
        ];
    }

    /**
     * The whole value of a weekly exception report is that its silence means
     * something. A run that mails "nothing found" every Monday is a run whose
     * thirty-first message — the one with a row in it — arrives in a folder
     * nobody opens.
     */
    public function test_a_clean_week_sends_nothing(): void
    {
        Mail::fake();

        $organization = $this->organization();

        $this->customer($organization, 'Maria Souza', '5520999998888');
        $this->customer($organization, 'João Lima', '5520981234567');

        $this->artisan('akop:phone-duplicates --mail')->assertExitCode(0);

        Mail::assertNotQueued(PhoneDuplicatesFound::class);
    }

    /**
     * The case the unique index cannot catch, which is the only reason this
     * check outlived the migration: two spellings of one line are two different
     * strings to Postgres, so the index is satisfied and the customer is still
     * split in two.
     */
    public function test_a_split_line_is_reported_to_operations(): void
    {
        Mail::fake();
        config(['akop.ops_email' => 'ops@akop.example']);

        $organization = $this->organization();

        $this->customer($organization, 'João Lima', '5520981234567');
        $this->customer($organization, 'João L.', '552081234567');

        $this->artisan('akop:phone-duplicates --mail')->assertExitCode(0);

        Mail::assertQueued(
            PhoneDuplicatesFound::class,
            fn (PhoneDuplicatesFound $mail) => $mail->hasTo('ops@akop.example')
                && $mail->blocking === []
                && count($mail->split) === 1
                && $mail->split[0]['spellings'] === '552081234567, 5520981234567'
                && $mail->split[0]['organization'] === (string) $organization,
        );
    }

    /**
     * Without `--mail` the command is what it always was: a report somebody
     * reads on screen, run by hand during a deploy. Queueing from those runs
     * would put the deploy's own rehearsal into the weekly signal.
     */
    public function test_a_manual_run_never_mails(): void
    {
        Mail::fake();

        $organization = $this->organization();

        $this->customer($organization, 'João Lima', '5520981234567');
        $this->customer($organization, 'João L.', '552081234567');

        $this->artisan('akop:phone-duplicates')->assertExitCode(0);

        Mail::assertNotQueued(PhoneDuplicatesFound::class);
    }

    /**
     * A found duplicate with nowhere to report it must fail loudly.
     *
     * This is the failure the schedule is least able to survive quietly: a
     * missing AKOP_OPS_EMAIL makes the weekly run produce exactly what a clean
     * database produces — no e-mail — so without a non-zero exit the check
     * would go on reporting nothing, for months, while being broken.
     */
    public function test_it_fails_when_there_is_a_finding_and_no_address(): void
    {
        Mail::fake();
        config(['akop.ops_email' => null]);

        $organization = $this->organization();

        $this->customer($organization, 'João Lima', '5520981234567');
        $this->customer($organization, 'João L.', '552081234567');

        $this->artisan('akop:phone-duplicates --mail')
            ->expectsOutputToContain('AKOP_OPS_EMAIL')
            ->assertExitCode(1);

        Mail::assertNotQueued(PhoneDuplicatesFound::class);
    }

    /**
     * The report is read on a phone, away from the terminal that would say
     * which database it came from — and a list of duplicate ids looks the same
     * whichever one it is. `identify()` already learned this on screen, after a
     * development run of this command was taken for the production audit.
     */
    public function test_the_report_names_the_environment_it_came_from(): void
    {
        Mail::fake();
        config(['akop.ops_email' => 'ops@akop.example']);

        $organization = $this->organization();

        $this->customer($organization, 'João Lima', '5520981234567');
        $this->customer($organization, 'João L.', '552081234567');

        $this->artisan('akop:phone-duplicates --mail');

        Mail::assertQueued(
            PhoneDuplicatesFound::class,
            fn (PhoneDuplicatesFound $mail) => $mail->environment === app()->environment()
                && $mail->database === $this->owner()->getConfig()['database']
                && str_contains($mail->envelope()->subject, app()->environment()),
        );
    }

    /**
     * Every assertion above runs under `Mail::fake()`, which records the
     * Mailable and never renders it — so a Blade that throws, or one printing
     * the raw Postgres array literal `{551…,551…}`, passes all of them. This is
     * the only test that makes the view actually run.
     */
    public function test_the_report_renders_the_lines_it_carries(): void
    {
        $body = (new PhoneDuplicatesFound(
            blocking: [],
            split: [[
                'line' => '5520981234567',
                'spellings' => '552081234567, 5520981234567',
                'organization' => '7',
                'records' => '48, 91',
            ]],
            sellers: [],
            scanned: 51,
            environment: 'production',
            database: 'akop_pro',
        ))->render();

        $this->assertStringContainsString('552081234567, 5520981234567', $body);
        $this->assertStringContainsString('48, 91', $body);
        $this->assertStringContainsString('akop_pro', $body);

        // An empty list must not print its own heading — three headings over
        // one row would read as three findings.
        $this->assertStringNotContainsString('mesma grafia repetida', $body);
    }

    /**
     * A colleague is a thread under every teammate who talks to them — one per
     * owner, by design (README, "Colleague conversations") — under either
     * spelling. None of that is a duplicate customer, and the numbers are not
     * customers carrying a number either.
     */
    public function test_colleague_threads_are_not_duplicates(): void
    {
        $organization = $this->organization();
        $owners = collect(['Ana', 'Carla'])->map(fn (string $name) => $this->owner()->table('users')->insertGetId([
            'organization_id' => $organization, 'name' => $name, 'role' => 'salesperson', 'created_at' => now(), 'updated_at' => now(),
        ]));

        $this->customer($organization, 'Pedro Lima', '5520987650002', kind: 'colleague', ownerId: $owners[0]);
        $this->customer($organization, 'Pedro Lima', '5520987650002', kind: 'colleague', ownerId: $owners[1]);
        $this->customer($organization, 'Pedro Lima', '552087650002', kind: 'colleague', ownerId: $owners[1], deleted: true);
        $this->customer($organization, 'Pedro Lima', '552087650002', kind: 'colleague', ownerId: $owners[0]);

        try {
            $duplicates = app(PhoneDuplicates::class);

            $this->assertSame([], $duplicates->blocking());
            $this->assertSame([], $duplicates->split());
            $this->assertSame(0, $duplicates->customersCarryingANumber());
        } finally {
            $this->owner()->table('customers')->where('organization_id', $organization)->delete();
            $this->owner()->table('users')->whereIn('id', $owners)->delete();
        }
    }

    private function organization(): int
    {
        $slug = 'audit-'.uniqid();

        $id = $this->owner()->table('organizations')->insertGetId([
            'name' => $slug,
            'slug' => $slug,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->organizationIds[] = $id;

        return $id;
    }

    private function customer(int $organizationId, string $name, string $whatsappNumber, bool $deleted = false, string $kind = 'customer', ?int $ownerId = null): void
    {
        $this->owner()->table('customers')->insert([
            'organization_id' => $organizationId,
            'kind' => $kind,
            'assigned_to' => $ownerId,
            'name' => $name,
            'whatsapp_number' => $whatsappNumber,
            'phone' => $whatsappNumber,
            'deleted_at' => $deleted ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function owner(): Connection
    {
        return DB::connection(TenantDatabase::OWNER_CONNECTION);
    }
}
