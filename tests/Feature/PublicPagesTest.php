<?php

namespace Tests\Feature;

use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Everything a visitor reaches before logging in. None of it has a controller
 * worth testing — the point is that the Blade compiles and the layout renders,
 * which is exactly what nothing else in the suite touches: a broken component
 * on the sign-in page or on the privacy policy would only show up in front of
 * whoever Meta's App Review sent there.
 */
class PublicPagesTest extends TestCase
{
    use RefreshesTenantDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function guestPageProvider(): array
    {
        return [
            'login' => ['login.create'],
            'register' => ['register.create'],
            'forgot password' => ['password.request'],
            // Required by App Review, and linked from Meta's own console.
            'privacy policy' => ['legal.privacy'],
            'terms of use' => ['legal.terms'],
            'data deletion' => ['legal.data-deletion'],
        ];
    }

    #[DataProvider('guestPageProvider')]
    public function test_it_renders_for_a_visitor(string $route): void
    {
        $this->get(route($route))->assertOk();
    }

    /**
     * The public pages describe the connection that exists: the direct connection, a
     * linked device, for a WhatsApp Business app and a personal WhatsApp alike
     * (owner, 2026-11-28). The Chrome extension was removed on 2026-10-28 and
     * Embedded Signup no longer connects a new number, so neither may be what a
     * visitor — or a privacy policy — is told happens.
     */
    public function test_the_public_pages_describe_the_linked_device_connection(): void
    {
        $privacy = $this->get(route('legal.privacy'))->assertOk()->getContent();
        $deletion = $this->get(route('legal.data-deletion'))->assertOk()->getContent();

        foreach ([$privacy, $deletion] as $page) {
            $this->assertStringNotContainsStringIgnoringCase('extensão para Chrome', $page);
            $this->assertStringNotContainsString('integração oficial do WhatsApp Business', $page);
        }

        $this->assertStringContainsString('O seu WhatsApp conectado como aparelho', $privacy);
        $this->assertStringContainsString('não é oficial do WhatsApp', $privacy);
        $this->assertStringContainsString('WhatsApp conectado como aparelho', $deletion);
    }

    /**
     * Names, not URLs: a data provider is static and runs before the application
     * boots, so `route()` is not resolvable here.
     *
     * @return array<string, array{string, array<string, string>}>
     */
    public static function ajaxFormPageProvider(): array
    {
        return [
            'login' => ['login.create', []],
            'forgot password' => ['password.request', []],
            'reset password' => ['password.reset', ['token' => 'token-qualquer']],
        ];
    }

    /**
     * Every AJAX button on a guest form has to be a **submit**.
     *
     * `ajax-post.js` listens for the form's `submit` as well as the click, and
     * implicit submission — pressing Enter in a field — only happens when the form
     * has a submit button. With `type="button"` there is no submit event, so Enter
     * does nothing at all and there is no error anywhere.
     *
     * What makes it nasty is that the browser submits a single-field form on Enter
     * regardless, so the bug hides on `forgot-password` and only shows on the forms
     * with two or more fields — which reads as intermittent. Three of the guest
     * forms shipped with it (the old sign-up form, `reset-password`, and this
     * same `forgot-password` where it was invisible).
     */
    #[DataProvider('ajaxFormPageProvider')]
    public function test_the_ajax_button_on_a_guest_form_is_a_submit(string $routeName, array $parameters): void
    {
        $html = $this->get(route($routeName, $parameters))->assertOk()->getContent();

        $this->assertMatchesRegularExpression(
            '/<button[^>]*\btype="submit"[^>]*\bdata-ak-ajax=/s',
            $html,
            'O botão de AJAX desta tela não é submit — Enter não vai submeter o formulário.',
        );

        $this->assertDoesNotMatchRegularExpression(
            '/<button[^>]*\btype="button"[^>]*\bdata-ak-ajax=/s',
            $html,
        );
    }

    /** There is no page at `/`: it leads to the one that applies. */
    public function test_the_root_leads_a_visitor_to_sign_in_and_a_person_to_their_profile(): void
    {
        $this->get('/')->assertRedirect(route('login.create'));

        $user = User::factory()->create();

        $this->actingAs($user)->get('/')->assertRedirect(route('profile.show', $user));
    }

    /**
     * Written out rather than through `route()`: these addresses are registered
     * in Meta's console, and a renamed path would break them with the suite green.
     */
    public function test_the_addresses_registered_with_meta_answer(): void
    {
        foreach (['/privacy-policy', '/terms-of-use', '/data-deletion'] as $path) {
            $this->get($path)->assertOk();
        }
    }

    /** The date is when the text last changed, not the day it is read. */
    public function test_the_legal_pages_do_not_date_themselves_by_the_clock(): void
    {
        $this->travelTo('2031-03-15 12:00');

        foreach (['legal.privacy', 'legal.terms', 'legal.data-deletion'] as $page) {
            $this->get(route($page))->assertOk()
                ->assertSeeText('Última atualização: ')
                ->assertDontSeeText('março de 2031');
        }
    }

    /** Nothing else leads to them now, and a visitor must be able to read them before signing up. */
    public function test_the_sign_in_and_sign_up_pages_link_to_the_legal_ones(): void
    {
        foreach (['login.create', 'register.create'] as $page) {
            $response = $this->get(route($page))->assertOk();

            foreach (['legal.privacy', 'legal.terms', 'legal.data-deletion'] as $legal) {
                $response->assertSee('href="'.route($legal).'"', false);
            }
        }
    }
}
