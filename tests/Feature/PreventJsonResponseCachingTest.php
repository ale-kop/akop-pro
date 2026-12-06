<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * `execute-filters.js` pushes the filtered URL into the address bar and then
 * fetches that very same URL — which serves HTML or JSON depending on the
 * `Accept` header. With no `Vary` and no `no-store`, the browser is free to hand
 * the cached JSON back on a Back navigation, and the user reads
 * `{"updatableSlots": …}` instead of the page.
 *
 * The middleware is global, so the route here is only a vehicle — but it is the
 * real customer list on purpose, not the sandbox mock: that is the screen with
 * filters, the one the bug showed up on.
 */
class PreventJsonResponseCachingTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_json_responses_are_marked_non_cacheable(): void
    {
        $response = $this->actingAs(User::factory()->create())
            ->getJson(route('customers.index'));

        $response->assertOk();
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    /**
     * The HTML at that same URL keeps whatever the session middleware gave it —
     * the fix is about the JSON twin, not about making the app uncacheable.
     */
    public function test_html_response_for_the_same_route_is_not_forced_no_store(): void
    {
        $response = $this->actingAs(User::factory()->create())
            ->get(route('customers.index'));

        $response->assertOk();
        $this->assertNotSame('no-store, private', $response->headers->get('Cache-Control'));
    }
}
