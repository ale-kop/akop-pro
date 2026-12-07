<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * What `SetSecurityHeaders` tells the browser: where script may come from, that
 * nobody may frame the app, and what travels in a `Referer` — some of its URLs
 * are secrets, rendered by pages that pull fonts from a third party.
 *
 * None of these fails with a symptom. A missing header changes nothing anybody
 * sees, and a view with script the policy refuses renders exactly the same, with
 * a dead button.
 */
class SecurityHeadersTest extends TestCase
{
    use RefreshesTenantDatabase;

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
    public function test_a_guest_page_carries_the_headers(string $route): void
    {
        $response = $this->get(route($route))->assertOk();

        $this->assertStamped($response);
    }

    public function test_an_authenticated_page_carries_them_too(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('profile.show', $user))->assertOk();

        $this->assertStamped($response);
    }

    /**
     * Half this app answers JSON from the same routes that serve HTML.
     */
    public function test_a_json_response_carries_them_too(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->getJson(route('customers.index'))->assertOk();

        $this->assertStamped($response);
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
    public function test_a_redirect_carries_them_too(): void
    {
        $response = $this->get(route('organization.index'))
            ->assertRedirect(route('login.create'));

        $this->assertStamped($response);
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
    public function test_error_responses_carry_them_too(): void
    {
        $salesperson = User::factory()->create();

        $forbidden = $this->actingAs($salesperson)
            ->get(route('organization.index'))
            ->assertForbidden();

        $this->assertStamped($forbidden);

        $unprocessable = $this->actingAs($salesperson)
            ->patchJson(route('profile.update', $salesperson), ['name' => '', 'email' => 'nao-e-email'])
            ->assertStatus(422);

        $this->assertStamped($unprocessable);
    }

    public function test_script_comes_from_the_build_and_from_metas_sdk_only(): void
    {
        $this->assertSame(
            ["'self'", 'https://connect.facebook.net'],
            $this->directive($this->get(route('login.create')), 'script-src'),
        );
    }

    /**
     * `npm run dev` serves the assets from another origin, and without it in
     * the policy every page of a developer's machine is bare HTML.
     */
    public function test_the_vite_dev_server_is_allowed_only_while_it_runs(): void
    {
        $hot = tempnam(sys_get_temp_dir(), 'hot');
        file_put_contents($hot, "http://localhost:5173\n");
        Vite::useHotFile($hot);

        $response = $this->get(route('login.create'));
        unlink($hot);

        $this->assertContains('http://localhost:5173', $this->directive($response, 'script-src'));
        $this->assertContains('ws://localhost:5173', $this->directive($response, 'connect-src'));

        $this->assertNotContains('http://localhost:5173', $this->directive($this->get(route('login.create')), 'script-src'));
    }

    /**
     * The framework's exception page is inline script, and a developer needs
     * it. With debug off the same error is under the whole policy.
     */
    public function test_only_the_debug_page_goes_without_the_script_rule(): void
    {
        Route::get('/_boom', fn () => throw new RuntimeException('boom'))->middleware('web');

        config(['app.debug' => true]);
        $this->assertSame("frame-ancestors 'none'", $this->get('/_boom')->assertStatus(500)->headers->get('Content-Security-Policy'));

        config(['app.debug' => false]);
        $this->assertStamped($this->get('/_boom')->assertStatus(500));
    }

    /**
     * Mail is left out: it is never served by the app.
     */
    public function test_no_view_carries_script_the_policy_would_refuse(): void
    {
        $offenders = [];

        foreach (File::allFiles(resource_path('views')) as $file) {
            if (str_starts_with($file->getRelativePathname(), 'emails/')) {
                continue;
            }

            $markup = preg_replace('/\{\{--.*?--\}\}/s', '', $file->getContents());

            if (preg_match('/<script\b|\son[a-z]+\s*=\s*["\']|javascript:/i', $markup, $match)) {
                $offenders[] = $file->getRelativePathname().': '.trim($match[0]);
            }
        }

        $this->assertSame([], $offenders, 'The browser will not run these. Put the script in resources/js.');
    }

    private function assertStamped(TestResponse $response): void
    {
        $this->assertSame('strict-origin-when-cross-origin', $response->headers->get('Referrer-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
        $this->assertSame(["'none'"], $this->directive($response, 'frame-ancestors'));
        $this->assertNotContains("'unsafe-inline'", $this->directive($response, 'script-src'));
    }

    /**
     * @return array<int, string>
     */
    private function directive(TestResponse $response, string $name): array
    {
        $directives = collect(explode('; ', (string) $response->headers->get('Content-Security-Policy')))
            ->mapWithKeys(fn (string $directive) => [strtok($directive, ' ') => array_slice(explode(' ', $directive), 1)]);

        $this->assertArrayHasKey($name, $directives->all());

        return $directives[$name];
    }
}
