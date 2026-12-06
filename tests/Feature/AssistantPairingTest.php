<?php

namespace Tests\Feature;

use App\Actions\Assistant\PairSellerNumber;
use App\Exceptions\WhatsappNumberReassigned;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use App\Support\WhatsApp\PhoneNumber;
use Illuminate\Support\Facades\Exceptions;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Pairing is what gives the WhatsApp assistant an identity: a message arriving
 * from a bare phone number has to resolve to exactly one salesperson, in exactly
 * one organization, before anything else can happen.
 *
 * Two invariants carry the whole feature and are tested hardest here: the claim
 * runs with **no tenant** (the webhook has not resolved one and cannot — the
 * organization is a property of the user it is about to find), and the number
 * stored is **Meta's**, never anything typed into a form.
 */
class AssistantPairingTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_it_pairs_the_number_the_message_came_from(): void
    {
        $user = $this->seller();
        $code = app(PairSellerNumber::class)->issue($user);

        // The webhook has no tenant. If claim() needed one, this is where it
        // would start returning null in production and passing in tests.
        Tenancy::forget();

        $paired = app(PairSellerNumber::class)->claim($code, '+55 (20) 98888-0001');

        $this->assertNotNull($paired);
        $this->assertTrue($user->is($paired));

        Tenancy::useId($user->organization_id);

        $fresh = $user->fresh();

        // Normalized the same way every other WhatsApp number in the app is —
        // no "+", no separators, no leading zero.
        $this->assertSame('5520988880001', $fresh->whatsapp_number);
        $this->assertNotNull($fresh->whatsapp_verified_at);
        $this->assertTrue($fresh->whatsapp_notices);
        $this->assertNull($fresh->whatsapp_pairing_code);
        $this->assertNull($fresh->whatsapp_pairing_expires_at);
    }

    /**
     * A Brazilian mobile has no single spelling — Meta's `wa_id` may or may not
     * carry the 9th digit. Storing what the message actually arrived from is
     * what keeps the later lookup from missing by one character.
     */
    public function test_it_stores_the_number_meta_sent_and_not_a_typed_one(): void
    {
        $user = $this->seller();
        $code = app(PairSellerNumber::class)->issue($user);

        Tenancy::forget();

        app(PairSellerNumber::class)->claim($code, '552088880001');

        Tenancy::useId($user->organization_id);

        $this->assertSame('552088880001', $user->fresh()->whatsapp_number);
    }

    public function test_it_refuses_an_expired_code(): void
    {
        $user = $this->seller();
        $code = app(PairSellerNumber::class)->issue($user);

        $user->forceFill([
            'whatsapp_pairing_expires_at' => now()->subMinute(),
        ])->save();

        Tenancy::forget();

        $this->assertNull(app(PairSellerNumber::class)->claim($code, '5520988880001'));

        Tenancy::useId($user->organization_id);

        $this->assertNull($user->fresh()->whatsapp_number);
    }

    public function test_it_refuses_an_unknown_code(): void
    {
        $user = $this->seller();
        app(PairSellerNumber::class)->issue($user);

        Tenancy::forget();

        $this->assertNull(app(PairSellerNumber::class)->claim('ZZZZZZ', '5520988880001'));

        Tenancy::useId($user->organization_id);

        $this->assertNull($user->fresh()->whatsapp_number);
    }

    /**
     * `withoutGlobalScopes()` would also drop `SoftDeletingScope` and let a
     * member removed from the team keep answering commands forever. The action
     * uses the singular, named form for exactly this reason.
     */
    public function test_a_removed_member_cannot_pair(): void
    {
        $user = $this->seller();
        $code = app(PairSellerNumber::class)->issue($user);

        $user->delete();

        Tenancy::forget();

        $this->assertNull(app(PairSellerNumber::class)->claim($code, '5520988880001'));
    }

    /**
     * The number is globally unique, and possession is the stronger claim:
     * whoever just sent the message is demonstrably at the handset. Refusing
     * instead would strand a salesperson who changed companies behind a stale
     * row nobody can reach — and would turn a legitimate re-pairing into a
     * unique-index 500.
     */
    public function test_pairing_a_number_releases_it_from_whoever_held_it(): void
    {
        $previous = $this->seller();
        $previousCode = app(PairSellerNumber::class)->issue($previous);

        Tenancy::forget();

        app(PairSellerNumber::class)->claim($previousCode, '5520988880001');

        // A different person, in a different organization, at the same handset.
        $current = $this->seller();
        $currentCode = app(PairSellerNumber::class)->issue($current);

        Tenancy::forget();

        $paired = app(PairSellerNumber::class)->claim($currentCode, '5520988880001');

        $this->assertTrue($current->is($paired));

        Tenancy::useId($previous->organization_id);
        $this->assertNull($previous->fresh()->whatsapp_number);
        $this->assertNull($previous->fresh()->whatsapp_verified_at);
        $this->assertFalse($previous->fresh()->whatsapp_notices);

        Tenancy::useId($current->organization_id);
        $this->assertSame('5520988880001', $current->fresh()->whatsapp_number);
    }

    /**
     * Releasing is right and it is also silent, which inside one organization is
     * fine — the same person changed handsets — and across organizations is a
     * customer's assistant going dark for somebody else's onboarding. Nobody on
     * the losing side is told, and the symptom they get (notices stop, commands
     * ignored) points nowhere near the cause.
     *
     * The operation still proceeds: refusing would make a stale pairing left by
     * a salesperson who changed companies permanent, and put the fix behind
     * support. {@see WhatsappNumberReassigned}
     */
    public function test_taking_a_number_from_another_organization_is_reported(): void
    {
        Exceptions::fake();

        $previous = $this->seller();
        $previousCode = app(PairSellerNumber::class)->issue($previous);

        Tenancy::forget();
        app(PairSellerNumber::class)->claim($previousCode, '5520988880001');

        $current = $this->seller();
        $currentCode = app(PairSellerNumber::class)->issue($current);

        Tenancy::forget();
        app(PairSellerNumber::class)->claim($currentCode, '5520988880001');

        Exceptions::assertReported(fn (WhatsappNumberReassigned $e) => str_contains($e->getMessage(), '5520988880001')
            && str_contains($e->getMessage(), "organization #{$previous->organization_id}")
            && str_contains($e->getMessage(), "organization #{$current->organization_id}"));

        // And it went through anyway.
        Tenancy::useId($current->organization_id);
        $this->assertSame('5520988880001', $current->fresh()->whatsapp_number);
    }

    /**
     * The mirror image, and the reason the report filters by organization at
     * all: a corporate handset moving to the next salesperson on the same team
     * is the ordinary case this feature was built for. Reporting it would make
     * the alert worthless within a week.
     */
    public function test_handing_a_number_to_a_colleague_is_not_reported(): void
    {
        Exceptions::fake();

        $previous = $this->seller();
        $previousCode = app(PairSellerNumber::class)->issue($previous);

        Tenancy::forget();
        app(PairSellerNumber::class)->claim($previousCode, '5520988880001');

        Tenancy::useId($previous->organization_id);
        $colleague = User::factory()->create(['organization_id' => $previous->organization_id]);
        $colleagueCode = app(PairSellerNumber::class)->issue($colleague);

        Tenancy::forget();
        app(PairSellerNumber::class)->claim($colleagueCode, '5520988880001');

        Exceptions::assertNotReported(WhatsappNumberReassigned::class);
    }

    public function test_pairing_a_variant_releases_the_previous_spelling(): void
    {
        $previous = $this->seller();
        $previousCode = app(PairSellerNumber::class)->issue($previous);

        Tenancy::forget();

        app(PairSellerNumber::class)->claim($previousCode, '5520981234567');

        $current = $this->seller();
        $currentCode = app(PairSellerNumber::class)->issue($current);

        Tenancy::forget();

        $paired = app(PairSellerNumber::class)->claim($currentCode, '552081234567');

        $this->assertTrue($current->is($paired));

        Tenancy::useId($previous->organization_id);
        $this->assertNull($previous->fresh()->whatsapp_number);
        $this->assertNull($previous->fresh()->whatsapp_verified_at);
        $this->assertFalse($previous->fresh()->whatsapp_notices);

        Tenancy::useId($current->organization_id);
        $this->assertSame('552081234567', $current->fresh()->whatsapp_number);
    }

    /**
     * The lookup the webhook does on every inbound message, with no tenant.
     */
    public function test_a_verified_number_resolves_to_its_seller_without_a_tenant(): void
    {
        $user = $this->seller();
        $code = app(PairSellerNumber::class)->issue($user);

        Tenancy::forget();

        app(PairSellerNumber::class)->claim($code, '5520988880001');

        Tenancy::forget();

        $resolved = User::forWhatsappNumber('5520988880001');

        $this->assertNotNull($resolved);
        $this->assertSame($user->id, $resolved->id);
        $this->assertSame($user->organization_id, $resolved->organization_id);
    }

    public function test_a_verified_number_resolves_from_its_brazilian_variant(): void
    {
        $user = $this->seller();
        $code = app(PairSellerNumber::class)->issue($user);

        Tenancy::forget();

        app(PairSellerNumber::class)->claim($code, '5520981234567');

        Tenancy::forget();

        $resolved = User::forWhatsappNumber('552081234567');

        $this->assertNotNull($resolved);
        $this->assertSame($user->id, $resolved->id);
    }

    /**
     * The rows that predate the release-every-variant fix: one line paired in
     * two organizations under its two spellings, which the unique index on the
     * stored string never objected to. Both match the lookup now, and the seller
     * whose commands they are would otherwise change organization whenever
     * Postgres felt like returning the other row.
     */
    public function test_a_number_paired_twice_under_both_spellings_resolves_to_the_older_row(): void
    {
        $first = $this->seller(['whatsapp_number' => '5520981234567', 'whatsapp_verified_at' => now()]);
        $second = $this->seller(['whatsapp_number' => '552081234567', 'whatsapp_verified_at' => now()]);

        Tenancy::forget();

        $this->assertNotSame($first->organization_id, $second->organization_id);

        foreach (['5520981234567', '552081234567'] as $spelling) {
            $resolved = User::forWhatsappNumber($spelling);

            $this->assertNotNull($resolved);
            $this->assertSame($first->id, $resolved->id);
        }
    }

    public function test_an_unpaired_number_resolves_to_nobody(): void
    {
        $this->seller();

        Tenancy::forget();

        $this->assertNull(User::forWhatsappNumber('5520900000000'));
        $this->assertNull(User::forWhatsappNumber(''));
    }

    /**
     * The webhook checks for a pairing attempt before it knows who is writing —
     * it is the one thing an unrecognized number is allowed to send.
     */
    public function test_it_reads_the_code_out_of_the_message(): void
    {
        $this->assertSame('AB3D4F', PairSellerNumber::codeFrom('PAREAR AB3D4F'));
        $this->assertSame('AB3D4F', PairSellerNumber::codeFrom('  parear ab3d4f  '));
        $this->assertNull(PairSellerNumber::codeFrom('PAREAR'));
        $this->assertNull(PairSellerNumber::codeFrom('PAREAR AB3D'));
        $this->assertNull(PairSellerNumber::codeFrom('me manda o briefing do João'));
    }

    public function test_issuing_again_replaces_the_previous_code(): void
    {
        $user = $this->seller();

        $first = app(PairSellerNumber::class)->issue($user);
        $second = app(PairSellerNumber::class)->issue($user);

        $this->assertNotSame($first, $second);

        Tenancy::forget();

        $this->assertNull(app(PairSellerNumber::class)->claim($first, '5520988880001'));
        $this->assertNotNull(app(PairSellerNumber::class)->claim($second, '5520988880001'));
    }

    public function test_forgetting_clears_the_whole_channel(): void
    {
        $user = $this->seller();
        $code = app(PairSellerNumber::class)->issue($user);

        Tenancy::forget();
        app(PairSellerNumber::class)->claim($code, '5520988880001');

        Tenancy::useId($user->organization_id);
        app(PairSellerNumber::class)->forget($user->fresh());

        $fresh = $user->fresh();

        $this->assertNull($fresh->whatsapp_number);
        $this->assertNull($fresh->whatsapp_verified_at);
        $this->assertFalse($fresh->whatsapp_notices);

        Tenancy::forget();
        $this->assertNull(User::forWhatsappNumber('5520988880001'));
    }

    /**
     * The business line is the login handset. Once the login number changes
     * the old line corresponds to nobody, and leaving it assigned would keep
     * filing its customers' conversations under somebody no longer at that
     * phone.
     */
    public function test_pairing_a_different_handset_releases_the_lines_the_person_owned(): void
    {
        $user = $this->seller(['whatsapp_number' => '5520988880001', 'whatsapp_verified_at' => now()]);
        $line = $this->lineOwnedBy($user);

        $code = app(PairSellerNumber::class)->issue($user);
        Tenancy::forget();
        app(PairSellerNumber::class)->claim($code, '5520912345678');

        Tenancy::useId($user->organization_id);
        $this->assertNull($line->fresh()->user_id);
    }

    public function test_pairing_the_same_handset_in_its_other_spelling_keeps_the_lines(): void
    {
        $user = $this->seller(['whatsapp_number' => '5520988880001', 'whatsapp_verified_at' => now()]);
        $line = $this->lineOwnedBy($user);

        $code = app(PairSellerNumber::class)->issue($user);
        Tenancy::forget();
        app(PairSellerNumber::class)->claim($code, '552088880001');

        Tenancy::useId($user->organization_id);
        $this->assertSame($user->id, $line->fresh()->user_id);
    }

    public function test_unpairing_releases_the_lines_the_person_owned(): void
    {
        $user = $this->seller(['whatsapp_number' => '5520988880001', 'whatsapp_verified_at' => now()]);
        $line = $this->lineOwnedBy($user);

        app(PairSellerNumber::class)->forget($user->fresh());

        $this->assertNull($line->fresh()->user_id);
    }

    /**
     * A line's owner reads every message on it, and no screen chooses that
     * owner any more: whoever proves they hold the handset takes its line. A
     * company phone handed to the next seller, or a phone unpaired and paired
     * again, needs nobody else.
     */
    public function test_pairing_claims_the_line_that_is_the_handset(): void
    {
        $user = $this->seller();
        $line = $this->line($user->organization_id, null, '+55 20 98888-0001');

        $this->pair($user, '5520988880001');

        Tenancy::useId($user->organization_id);
        $this->assertSame($user->id, $line->fresh()->user_id);
    }

    public function test_pairing_takes_the_line_from_the_colleague_the_handset_came_from(): void
    {
        $previous = $this->seller(['whatsapp_number' => '5520988880001', 'whatsapp_verified_at' => now()]);
        $line = $this->lineOwnedBy($previous);
        $next = User::factory()->create(['organization_id' => $previous->organization_id]);

        $this->pair($next, '5520988880001');

        Tenancy::useId($previous->organization_id);
        $this->assertSame($next->id, $line->fresh()->user_id);
    }

    /**
     * Meta's `wa_id` may drop the ninth digit; the line is still that handset.
     */
    public function test_pairing_claims_the_line_in_its_other_spelling(): void
    {
        $user = $this->seller();
        $line = $this->line($user->organization_id, null, '+55 20 98888-0001');

        $this->pair($user, '552088880001');

        Tenancy::useId($user->organization_id);
        $this->assertSame($user->id, $line->fresh()->user_id);
    }

    public function test_pairing_claims_no_line_of_another_organization(): void
    {
        $stranger = $this->seller();
        $theirs = $this->line($stranger->organization_id, null, '+55 20 98888-0001');

        $user = $this->seller();
        $this->pair($user, '5520988880001');

        Tenancy::useId($stranger->organization_id);
        $this->assertNull($theirs->fresh()->user_id);
    }

    /**
     * A change of handset lets the old line go and takes the new one's: the
     * release runs after the claim, and must not undo it.
     */
    public function test_pairing_a_different_handset_keeps_the_line_of_the_new_one(): void
    {
        $user = $this->seller(['whatsapp_number' => '5520988880001', 'whatsapp_verified_at' => now()]);
        $old = $this->lineOwnedBy($user);
        $new = $this->line($user->organization_id, null, '+55 20 91234-5678');

        $this->pair($user, '5520912345678');

        Tenancy::useId($user->organization_id);
        $this->assertNull($old->fresh()->user_id);
        $this->assertSame($user->id, $new->fresh()->user_id);
    }

    public function test_unpairing_and_pairing_the_same_phone_again_puts_the_line_back(): void
    {
        $user = $this->seller(['whatsapp_number' => '5520988880001', 'whatsapp_verified_at' => now()]);
        $line = $this->lineOwnedBy($user);

        app(PairSellerNumber::class)->forget($user->fresh());
        $this->assertNull($line->fresh()->user_id);

        $this->pair($user->fresh(), '5520988880001');

        Tenancy::useId($user->organization_id);
        $this->assertSame($user->id, $line->fresh()->user_id);
    }

    private function pair(User $user, string $from): void
    {
        $code = app(PairSellerNumber::class)->issue($user);
        Tenancy::forget();
        app(PairSellerNumber::class)->claim($code, $from);
    }

    private function line(int $organizationId, ?User $owner, string $display): WhatsappNumber
    {
        Tenancy::useId($organizationId);

        $account = WhatsappAccount::create([
            'waba_id' => 'WABA-'.$organizationId.'-'.$display,
            'access_token' => 'token',
        ]);

        return WhatsappNumber::create([
            'whatsapp_account_id' => $account->id,
            'user_id' => $owner?->id,
            'phone_number_id' => 'LINE-'.$organizationId.'-'.PhoneNumber::normalize($display),
            'display_phone_number' => $display,
        ]);
    }

    private function lineOwnedBy(User $user): WhatsappNumber
    {
        $account = WhatsappAccount::create([
            'user_id' => $user->id,
            'waba_id' => 'WABA-'.$user->id,
            'access_token' => 'token',
        ]);

        return WhatsappNumber::create([
            'whatsapp_account_id' => $account->id,
            'user_id' => $user->id,
            'phone_number_id' => 'LINE-'.$user->id,
            'display_phone_number' => '+55 20 98888-0001',
        ]);
    }

    private function seller(array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(
            ['organization_id' => Organization::factory()->create()],
            $attributes,
        ));

        Tenancy::useId($user->organization_id);

        return $user;
    }
}
