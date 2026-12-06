<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Ceilings on the endpoints that spend AKOP's money per request.
 *
 * They are cost controls rather than authentication controls — every route here
 * is already behind a credential — so what they are for is the case where the
 * credential is real and the caller is not: a loop on an account nobody is
 * watching is an unbounded bill with nothing else to stop it.
 *
 * None of these tests lets a model call happen. The customers carry no
 * interactions and no open deal, which is the one case
 * `RecommendationService::for()` answers without asking anything, and
 * "Reler do zero" dispatches to a faked queue.
 */
class AiSpendLimitTest extends TestCase
{
    use RefreshesTenantDatabase;

    /**
     * One allowance across both buttons, not one each.
     *
     * They are the same act from the salesperson's side — "tell me about this
     * person" — and separate allowances would let somebody spend the sum of the
     * two while neither looked exhausted.
     *
     * The count is the assertion: a limiter that spent two of the allowance per
     * request — which is what sharing one counter between the hourly and daily
     * windows would do — trips on the eleventh rather than the twenty-first,
     * and this goes red.
     */
    public function test_the_two_analysis_buttons_share_one_hourly_allowance(): void
    {
        Queue::fake();

        $user = $this->signIn();
        $customer = $this->customer($user);

        // Twenty between them, alternating, so neither route can be the only
        // one filling the bucket.
        for ($i = 0; $i < 10; $i++) {
            $this->postJson(route('customers.conversation-insight.store', $customer))->assertOk();
            $this->postJson(route('customers.recommendation.store', $customer))->assertOk();
        }

        $this->postJson(route('customers.recommendation.store', $customer))->assertStatus(429);
        $this->postJson(route('customers.conversation-insight.store', $customer))->assertStatus(429);
    }

    /**
     * The allowance belongs to a person, not to an address.
     *
     * Keying on the IP would put a whole office behind one NAT into a single
     * bucket — throttling the team — while doing nothing at all about the case
     * this exists for, which is one credential in the wrong hands.
     */
    public function test_one_salesperson_hitting_the_ceiling_does_not_throttle_a_colleague(): void
    {
        Queue::fake();

        $organization = Organization::factory()->create();
        $mine = $this->signIn($organization);
        $customer = $this->customer($mine);

        for ($i = 0; $i < 20; $i++) {
            $this->postJson(route('customers.conversation-insight.store', $customer))->assertOk();
        }

        $this->postJson(route('customers.conversation-insight.store', $customer))->assertStatus(429);

        $this->signIn($organization);

        $this->postJson(route('customers.conversation-insight.store', $customer))->assertOk();
    }

    /**
     * The daily ceiling has to be a *day*, and it is the framework that makes
     * that true rather than anything in `AppServiceProvider`.
     *
     * Both windows are handed the *same* key by `rateLimitKey()`; what keeps
     * their counters apart is `Limit::fallbackKey()` appending
     * `attempts:N:decay:M` to it. That is a detail of Laravel's, relied on and
     * not restated — and if a future version stopped doing it, the daily limit
     * would inherit the hourly one's 3600-second timer and silently reset every
     * hour. It would still answer 429 under load and still read as working,
     * with the day-long ceiling simply absent. That is the shape of failure
     * this suite pins by rule rather than by symptom.
     *
     * Asserted on the definition rather than by driving a hundred and one
     * requests through the middleware: same statement, forty times the cost.
     */
    public function test_each_window_counts_separately_from_the_other(): void
    {
        $request = Request::create('/', 'POST');
        $request->setUserResolver(fn () => $this->signIn());

        $limits = RateLimiter::limiter('ai-analysis')($request);

        $this->assertCount(2, $limits, 'ai-analysis should carry an hourly and a daily limit');
        $this->assertNotSame(
            $limits[0]->key,
            $limits[1]->key,
            "ai-analysis's two windows share a cache key, so the longer one resets with the shorter",
        );
        $this->assertSame(3600, $limits[0]->decaySeconds);
        $this->assertSame(86400, $limits[1]->decaySeconds);
    }

    /**
     * The reads are deliberately outside all of this.
     *
     * `conversation-insight.show` is what the page polls every couple of seconds while an analysis it has already paid for is running.
     * Throttling them would not save a cent and would stop the screen finding
     * out about the answer.
     */
    public function test_the_polled_reads_are_not_throttled(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user);

        for ($i = 0; $i < 40; $i++) {
            $this->getJson(route('customers.conversation-insight.show', $customer))->assertOk();
        }
    }

    private function signIn(?Organization $organization = null): User
    {
        $user = User::factory()->create([
            'organization_id' => $organization ?? Organization::factory()->create(),
        ]);

        $this->actingAs($user);

        return $user;
    }

    private function customer(User $owner): Customer
    {
        return Customer::withoutGlobalScopes()->create([
            'organization_id' => $owner->organization_id,
            'assigned_to' => $owner->id,
            'created_by' => $owner->id,
            'name' => 'Fulano de Tal',
        ]);
    }
}
