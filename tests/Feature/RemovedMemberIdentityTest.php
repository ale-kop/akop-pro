<?php

namespace Tests\Feature;

use App\Actions\Assistant\PairSellerNumber;
use App\Actions\Auth\VerifyEmailAddress;
use App\Actions\Organizations\RemoveMember;
use App\Enums\UserRole;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * `users.email` and `users.whatsapp_number` are globally unique, on plain
 * indexes that know nothing about `deleted_at`. Removal is a soft delete, so a
 * member who left kept holding both from a row nothing in the product can see.
 *
 * Each thing that failed on that — a 500, or a message about an account that no
 * longer exists — is covered here.
 */
class RemovedMemberIdentityTest extends TestCase
{
    use RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    /**
     * A removed member's address is free for somebody else to put on their
     * account. Parked rather than freed, it would answer "esse e-mail já está
     * em outra conta" for an account nobody can see or reach.
     */
    public function test_the_address_of_a_removed_member_can_be_used_again(): void
    {
        $admin = $this->admin();
        $member = $this->invite('joao@empresa.example');

        app(RemoveMember::class)->handle($member);

        $verify = app(VerifyEmailAddress::class);
        $verify->request($admin, 'joao@empresa.example');

        $this->assertTrue($verify->confirm($admin->fresh(), $admin->fresh()->email_confirmation_code));
        $this->assertSame('joao@empresa.example', $admin->fresh()->email);
    }

    /**
     * The one most likely to happen: a corporate handset passed to the next
     * salesperson, who sends `PAREAR` and gets a unique violation.
     */
    public function test_the_handset_of_a_removed_member_can_be_paired_again(): void
    {
        $admin = $this->admin();
        $member = $this->invite('joao@empresa.example');

        $this->pair($member, '5520988880001');

        app(RemoveMember::class)->handle($member);

        $successor = $this->invite('maria@empresa.example');

        $paired = $this->pair($successor, '5520988880001');

        $this->assertTrue($paired->is($successor));
        $this->assertSame('5520988880001', $successor->fresh()->whatsapp_number);
    }

    /**
     * The row survives so history stays readable — `interactions.user_id` still
     * points at it — and knowing which person that was is the point of keeping
     * it. Only the two unique columns are handed back.
     */
    public function test_the_removed_row_keeps_its_name_and_stays_soft_deleted(): void
    {
        $this->admin();
        $member = $this->invite('joao@empresa.example');

        app(RemoveMember::class)->handle($member);

        $removed = User::withoutGlobalScope('organization')->withTrashed()->find($member->id);

        $this->assertNotNull($removed->deleted_at);
        $this->assertSame($member->name, $removed->name);
        $this->assertNull($removed->whatsapp_number);

        // Parked, not erased: unusable as an address, still readable as a record
        // of who it was.
        $this->assertStringStartsWith('joao@empresa.example', $removed->email);
        $this->assertStringEndsWith('.invalid', $removed->email);
    }

    /**
     * With no address there is nothing to release — and a parked suffix on its
     * own would be an address made up from nothing.
     */
    public function test_a_member_with_no_address_is_removed(): void
    {
        $admin = $this->admin();
        $member = User::factory()->create([
            'organization_id' => $admin->organization_id,
            'email' => null,
            'email_verified_at' => null,
        ]);

        app(RemoveMember::class)->handle($member);

        $removed = User::withoutGlobalScope('organization')->withTrashed()->find($member->id);

        $this->assertNotNull($removed->deleted_at);
        $this->assertNull($removed->email);
    }

    /**
     * Belt and braces for the rows removed before any of this existed: the
     * release query in `claim()` has to look past `deleted_at` too, because the
     * index does.
     */
    public function test_pairing_releases_a_handset_still_held_by_a_soft_deleted_row(): void
    {
        $admin = $this->admin();
        $legacy = $this->invite('antigo@empresa.example');

        $this->pair($legacy, '5520988880001');

        // Removed the way it happened before `RemoveMember` released anything.
        $legacy->delete();

        $successor = $this->invite('nova@empresa.example');

        $this->assertTrue($this->pair($successor, '5520988880001')->is($successor));
    }

    // ---------------------------------------------------------------- helpers

    private function admin(): User
    {
        $admin = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'role' => UserRole::Admin,
        ]);

        Tenancy::useId($admin->organization_id);

        return $admin;
    }

    /**
     * A member invited by e-mail and not yet in — how a member was added before
     * every account was born from a handset.
     */
    private function invite(string $email): User
    {
        return User::factory()->create([
            'organization_id' => Tenancy::current()->id,
            'name' => 'Membro '.$email,
            'email' => $email,
            'email_verified_at' => null,
            'password' => null,
        ]);
    }

    private function pair(User $member, string $from): ?User
    {
        $organizationId = $member->organization_id;

        $code = app(PairSellerNumber::class)->issue($member);

        Tenancy::forget();
        $paired = app(PairSellerNumber::class)->claim($code, $from);
        Tenancy::useId($organizationId);

        return $paired;
    }
}
