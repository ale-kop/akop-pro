<?php

namespace Tests\Feature;

use App\Actions\Agenda\RecordPendingRequests;
use App\Ai\TunedAgent;
use App\Enums\InteractionType;
use App\Enums\UsageFeature;
use App\Jobs\DetectPendingRequests;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\UsageEvent;
use App\Models\User;
use App\Support\Tenancy;
use App\Support\Usage\Measured;
use Illuminate\Support\Facades\Context;
use Tests\Concerns\DrivesTheAssistant;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Whose cost a usage row is (docs-and-specs/billing.md, "Per-seller
 * attribution"): whoever asked, otherwise whose work it is.
 *
 * Every test runs the work the way a worker does, with nobody signed in,
 * because that is where `auth()->id()` was null and the column went empty.
 */
class UsageAttributionTest extends TestCase
{
    use DrivesTheAssistant;
    use RefreshesTenantDatabase;

    public function test_a_scan_nobody_asked_for_is_the_customers_sellers(): void
    {
        [$seller, $customer] = $this->quietConversation();

        $this->scan($seller, $customer);

        $this->assertSame($seller->id, $this->row(UsageFeature::PendingRequest)->user_id);
    }

    /**
     * An administrator who opens a seller's customer pays for what they opened.
     */
    public function test_whoever_asked_is_named_over_the_customers_seller(): void
    {
        [$seller, $customer] = $this->quietConversation();
        $admin = User::factory()->create(['organization_id' => $seller->organization_id]);

        Measured::by($admin->id, fn () => $this->scan($seller, $customer));

        $this->assertSame($admin->id, $this->row(UsageFeature::PendingRequest)->user_id);
    }

    /**
     * A reading clicked on the customer page runs in the worker, where
     * nobody is signed in. The payload is what carries the clicker there.
     */
    public function test_a_job_dispatched_by_a_signed_in_person_carries_them_to_the_worker(): void
    {
        $admin = $this->seller();
        $this->actingAs($admin);

        $payload = Context::dehydrate();

        $this->worker($payload);

        $this->assertSame($admin->id, Measured::user());
    }

    public function test_a_name_given_inside_the_request_is_the_one_carried(): void
    {
        $admin = $this->seller();
        $seller = User::factory()->create(['organization_id' => $admin->organization_id]);
        $this->actingAs($admin);

        $payload = Measured::by($seller->id, fn () => Context::dehydrate());

        $this->worker($payload);

        $this->assertSame($seller->id, Measured::user());
    }

    public function test_a_job_nobody_signed_in_dispatched_carries_nobody(): void
    {
        $this->worker(Context::dehydrate());

        $this->assertNull(Measured::user());
    }

    /**
     * Long-lived worker: a name left behind would bill the next job's calls
     * to the previous job's seller.
     */
    public function test_a_name_does_not_outlive_its_scope(): void
    {
        Measured::by(7, fn () => null);
        Measured::as(UsageFeature::Briefing, fn () => null, owner: 8);

        $this->assertNull(Measured::user());
    }

    /**
     * The seller who wrote to the assistant asked for everything its answer
     * spends: the classifier has no customer to fall back on, so without the
     * job naming them its row would be nobody's.
     */
    public function test_everything_an_assistant_answer_spends_is_the_sellers(): void
    {
        $seller = $this->pairedSeller();

        $this->ask($seller, 'me ajuda com uma coisa aqui', 'help', null);

        $rows = UsageEvent::all();

        $this->assertTrue($rows->contains('feature', UsageFeature::AssistantIntent));
        $this->assertTrue($rows->contains('feature', UsageFeature::AssistantReply));
        $this->assertSame([$seller->id], $rows->pluck('user_id')->unique()->values()->all());
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array{0: User, 1: Customer}
     */
    private function quietConversation(): array
    {
        $seller = $this->seller();
        $customer = $this->customer($seller, 'Marcos Silva');

        Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $seller->id,
            'type' => InteractionType::WhatsApp,
            'content' => 'Consegue me mandar a proposta revisada até sexta?',
            'occurred_at' => now()->subHours(2),
            'metadata' => ['direction' => 'in', 'wa_message_id' => 'wamid.'.uniqid()],
        ]);

        return [$seller, $customer];
    }

    private function scan(User $seller, Customer $customer): void
    {
        TunedAgent::fake([json_encode(['pending' => [], 'promises' => []])]);
        Tenancy::forget();

        (new DetectPendingRequests($seller->organization_id, $customer->id))
            ->handle(app(RecordPendingRequests::class));

        Tenancy::useId($seller->organization_id);
    }

    /**
     * What a worker does with a payload: nobody signed in, the context it
     * carried and nothing else.
     *
     * @param  ?array<string, mixed>  $payload
     */
    private function worker(?array $payload): void
    {
        auth()->logout();
        $this->app['auth']->forgetGuards();
        Context::flush();
        Context::hydrate($payload);
    }

    private function row(UsageFeature $feature): UsageEvent
    {
        return UsageEvent::where('feature', $feature)->sole();
    }
}
