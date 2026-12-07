<?php

namespace Tests\Feature;

use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Some of this app's URLs are secrets. A team invitation is a signed link with
 * the signature in the query string, and the reset link carries its token the
 * same way — and both are rendered by pages that pull fonts from
 * `fonts.googleapis.com`, which fires a cross-origin request carrying a
 * `Referer`.
 *
 * Every current browser already defaults to a policy that would not leak the
 * path, so this header changes no behaviour today. That is the point: it makes
 * the guarantee a property of the application rather than of whichever browser
 * the person opened the invitation in.
 */
class ReferrerPolicyTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const POLICY = 'strict-origin-when-cross-origin';

    /**
     * @return array<string, array{string}>
     */
    public static function guestPageProvider(): array
    {
        return [
            'privacy policy' => ['legal.privacy'],
            'login' => ['login.create'],
            // The one that actually carries a secret in the query string.
            'forgot password' => ['password.request'],
        ];
    }

    #[DataProvider('guestPageProvider')]
    public function test_a_guest_page_states_the_referrer_policy(string $route): void
    {
        $response = $this->get(route($route))->assertOk();

        $this->assertSame(self::POLICY, $response->headers->get('Referrer-Policy'));
    }

    public function test_an_authenticated_page_states_it_too(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('profile.show', $user))->assertOk();

        $this->assertSame(self::POLICY, $response->headers->get('Referrer-Policy'));
    }

    /**
     * Half this app answers JSON from the same routes that serve HTML.
     */
    public function test_a_json_response_states_it_too(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->getJson(route('customers.index'))->assertOk();

        $this->assertSame(self::POLICY, $response->headers->get('Referrer-Policy'));
    }

    /**
     * The guest redirect is the one response the middleware genuinely cannot
     * reach: `AuthenticationException` unwinds past it, so the header comes from
     * the `respond()` hook in bootstrap/app.php instead. Gut that hook and this
     * is the only test here that goes red — which is what says the hook is
     * carrying something the middleware is not.
     *
     * It is also the response a visitor following a stale invitation link lands
     * on, which is why it is worth the second mechanism.
     */
    public function test_a_redirect_states_it_too(): void
    {
        $response = $this->get(route('organization.index'))
            ->assertRedirect(route('login.create'));

        $this->assertSame(self::POLICY, $response->headers->get('Referrer-Policy'));
    }

    /**
     * A 403 and a 422 are error responses, but they are *not* the escaping kind:
     * both are raised inside the routing pipeline, converted to responses there,
     * and flow back out through the middleware like any other. Verified — gutting
     * the `respond()` hook leaves these green.
     *
     * They are pinned anyway because that is a framework detail nobody should
     * have to re-derive: if it ever changes, the header stops being on the
     * validation errors the whole app returns and nothing else would notice.
     */
    public function test_error_responses_state_it_too(): void
    {
        $salesperson = User::factory()->create();

        $forbidden = $this->actingAs($salesperson)
            ->get(route('organization.index'))
            ->assertForbidden();

        $this->assertSame(self::POLICY, $forbidden->headers->get('Referrer-Policy'));

        $unprocessable = $this->actingAs($salesperson)
            ->patchJson(route('profile.update', $salesperson), ['name' => '', 'email' => 'nao-e-email'])
            ->assertStatus(422);

        $this->assertSame(self::POLICY, $unprocessable->headers->get('Referrer-Policy'));
    }
}
