<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The half of "one line, one customer" that PHP cannot hold.
 *
 * `RecordWhatsAppEvent` reads before it writes, and Meta splits a first message
 * into separate deliveries — a text, then its attachment — that two workers can
 * take at the same moment. Both read nothing and both insert. The variant-aware
 * lookup does not help: the two deliveries carry the *same* spelling, so this is
 * not a folding problem but a timing one, and the only place a timing problem
 * closes is the database.
 *
 * What the partial unique index promises is asserted here directly rather than
 * inferred from the migration file, because an index is exactly the kind of
 * thing that can be quietly absent — the app behaves normally until two writes
 * land in the same millisecond, which no ordinary test does.
 *
 * **What is deliberately not covered here:** the branch where the losing writer
 * catches the violation and returns the winner's row (`createOrFirst` in
 * `RecordWhatsAppEvent::customer()` and `RecordOutboundMessage::customer()`).
 * Reproducing it needs a *committed* row from another connection to appear
 * between the lookup and the insert, and this suite cannot stage that: its
 * transaction hides the fixtures from any second connection, and
 * `createOrFirst`'s savepoint — taken only because a transaction is open, which
 * never happens on a queue worker — rolls the planted row back along with the
 * failed insert. Every arrangement tried turned into a different failure than
 * the one under test. What is covered is that the constraint exists and refuses
 * the duplicate, which is the half that could silently go missing; the catch
 * itself is Laravel's `createOrFirst`, unmodified.
 */
class CustomerNumberUniquenessTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_the_same_number_cannot_be_stored_twice_in_one_organization(): void
    {
        $account = $this->account();

        Tenancy::useId($account->organization_id);

        $this->customer('5520981234567');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->customer('5520981234567');
    }

    /**
     * The index is per organization, so two teams selling to the same person is
     * two records and not a conflict — the same thing `ReservedNumbers` relies
     * on when it treats another organization's seller as a legitimate customer.
     */
    public function test_two_organizations_may_each_hold_the_same_number(): void
    {
        $accounts = [
            $this->account(),
            $this->account(wabaId: '9999', slug: 'globex', phoneNumberId: '3333'),
        ];

        foreach ($accounts as $account) {
            Tenancy::useId($account->organization_id);
            $this->customer('5520981234567');
        }

        // Asserted one tenant at a time rather than counted across both. A
        // cross-tenant count has nowhere to run: `withoutGlobalScopes()` drops
        // the Eloquent scope and leaves RLS filtering, and the owner connection,
        // which does bypass RLS, cannot see rows the suite's transaction still
        // holds. Each organization seeing exactly its own row is the claim
        // anyway.
        foreach ($accounts as $account) {
            Tenancy::useId($account->organization_id);

            $this->assertSame(1, Customer::where('whatsapp_number', '5520981234567')->count());
        }
    }

    /**
     * A removed customer must not lock their number out of the organization
     * forever. The index says `deleted_at IS NULL` for this, and it is also what
     * keeps it consistent with `akop:phone-duplicates`, which ignored
     * soft-deleted rows when it cleared the way for this migration.
     */
    public function test_a_removed_customer_does_not_hold_the_number_hostage(): void
    {
        $account = $this->account();

        Tenancy::useId($account->organization_id);

        $this->customer('5520981234567')->delete();

        $returning = $this->customer('5520981234567');

        $this->assertModelExists($returning);
        $this->assertSame(1, Customer::count());
    }

    private function customer(string $whatsappNumber, string $name = 'Maria Souza'): Customer
    {
        return Customer::create([
            'name' => $name,
            'whatsapp_number' => $whatsappNumber,
            'phone' => $whatsappNumber,
        ]);
    }

    private function account(
        string $wabaId = '1111',
        string $slug = 'akop',
        string $phoneNumberId = '2222',
        ?int $organizationId = null,
    ): WhatsappAccount {
        $user = User::factory()->create([
            'organization_id' => $organizationId ?? Organization::factory()->create(['slug' => $slug]),
        ]);

        $account = WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $user->organization_id,
            'user_id' => $user->id,
            'waba_id' => $wabaId,
            'access_token' => 'token-do-cliente',
        ]);

        WhatsappNumber::withoutGlobalScopes()->create([
            'organization_id' => $account->organization_id,
            'whatsapp_account_id' => $account->id,
            'user_id' => $user->id,
            'phone_number_id' => $phoneNumberId,
            'display_phone_number' => '+55 20 90000-'.substr($phoneNumberId, -4),
        ]);

        return $account;
    }
}
