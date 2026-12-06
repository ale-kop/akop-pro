<?php

namespace Tests\Feature;

use App\Enums\AssistantNotice;
use App\Enums\NoticeSendOutcome;
use App\Models\Customer;
use App\Models\NoticeSend;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * `/aviso/{send}`, the button of a WhatsApp notice: public, reading nothing for
 * a guest, and only ever opening its own recipient's send.
 */
class NoticeLinkTest extends TestCase
{
    use RefreshesTenantDatabase;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seller = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        Tenancy::useId($this->seller->organization_id);
    }

    public function test_the_recipient_lands_on_the_customer_and_the_first_open_is_kept(): void
    {
        $customer = $this->customer();
        $send = $this->send($customer->id);

        $this->actingAs($this->seller)->get(route('notices.open', $send->id))
            ->assertRedirect(route('customers.show', $customer));

        $first = $send->fresh()->opened_at;
        $this->assertNotNull($first);
        $this->assertFalse($send->fresh()->opened_after_login);

        $this->travel(2)->hours();
        $this->get(route('notices.open', $send->id))->assertRedirect(route('customers.show', $customer));

        $this->assertTrue($first->equalTo($send->fresh()->opened_at));
    }

    public function test_a_send_about_nobody_opens_the_home(): void
    {
        $send = $this->send(null);

        $this->actingAs($this->seller)->get(route('notices.open', $send->id))
            ->assertRedirect(route('profile.show', $this->seller));
    }

    public function test_a_customer_since_deleted_opens_the_home(): void
    {
        $customer = $this->customer();
        $send = $this->send($customer->id);
        $customer->delete();

        $this->actingAs($this->seller)->get(route('notices.open', $send->id))
            ->assertRedirect(route('profile.show', $this->seller));
    }

    /** A forwarded link opens nothing, and does not count as opened. */
    public function test_somebody_elses_send_is_not_found(): void
    {
        $send = $this->send(null);
        $colleague = User::factory()->create(['organization_id' => $this->seller->organization_id]);

        $this->actingAs($colleague)->get(route('notices.open', $send->id))->assertNotFound();

        $this->assertNull($send->fresh()->opened_at);
    }

    public function test_another_organizations_send_is_not_found(): void
    {
        $send = $this->send(null);
        $outsider = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        $this->actingAs($outsider)->get(route('notices.open', $send->id))->assertNotFound();

        Tenancy::useId($this->seller->organization_id);
        $this->assertNull($send->fresh()->opened_at);
    }

    /**
     * A guest learns nothing from the id and never touches the table: there is
     * no tenant to read it under. And nobody who never signed in is told their
     * session expired.
     */
    public function test_a_guest_gets_the_same_answer_for_any_id_and_reads_nothing(): void
    {
        $send = $this->send(null);
        Tenancy::forget();

        DB::enableQueryLog();

        foreach ([$send->id, 999999] as $id) {
            $this->flushSession();

            $this->get(route('notices.open', $id))
                ->assertRedirect(route('login.create'))
                ->assertSessionHas('status', 'Entre para ver o aviso.')
                ->assertSessionHas('url.intended', route('notices.open', $id));
        }

        $this->assertEmpty(collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'notice_sends')));
    }

    public function test_a_guest_signs_in_and_arrives_counted_as_having_needed_to(): void
    {
        $customer = $this->customer();
        $send = $this->send($customer->id);
        $this->seller->forceFill(['password' => bcrypt('segredo-forte-123')])->save();
        Tenancy::forget();

        $this->get(route('notices.open', $send->id))->assertRedirect(route('login.create'));

        $this->postJson(route('login.store'), ['email' => $this->seller->email, 'password' => 'segredo-forte-123'])
            ->assertJson(['redirect' => route('notices.open', $send->id)]);

        $this->get(route('notices.open', $send->id))->assertRedirect(route('customers.show', $customer));

        Tenancy::useId($this->seller->organization_id);
        $this->assertNotNull($send->fresh()->opened_at);
        $this->assertTrue($send->fresh()->opened_after_login);
    }

    /**
     * Seen on the first real send: four hits from Meta in one second, before
     * anybody had touched the phone.
     */
    public function test_metas_own_fetch_of_the_link_is_not_somebody_opening_it(): void
    {
        $send = $this->send(null);
        Tenancy::forget();
        Log::spy();

        $this->withHeader('User-Agent', 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)')
            ->get(route('notices.open', $send->id))
            ->assertRedirect(route('login.create'))
            ->assertSessionMissing('url.intended')
            ->assertSessionMissing('notice_link_guest');

        Log::shouldNotHaveReceived('info', ['Notice link opened', \Mockery::any()]);
    }

    public function test_an_id_that_is_not_a_number_is_not_this_route(): void
    {
        $this->get('/aviso/abc')->assertNotFound();
    }

    private function customer(): Customer
    {
        return Customer::create(['name' => 'Marcos Silva', 'assigned_to' => $this->seller->id, 'created_by' => $this->seller->id]);
    }

    private function send(?int $customerId): NoticeSend
    {
        return NoticeSend::create([
            'user_id' => $this->seller->id,
            'notice' => AssistantNotice::FailedMessage,
            'customer_id' => $customerId,
            'outcome' => NoticeSendOutcome::Accepted,
        ]);
    }
}
