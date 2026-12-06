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
 * on the landing page or on the privacy policy would only show up in front of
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
            'landing' => ['home'],
            'login' => ['login.create'],
            'register' => ['register.create'],
            'forgot password' => ['password.request'],
            // Required by App Review, and linked from Meta's own console.
            'privacy policy' => ['marketing.privacy'],
            'terms of use' => ['marketing.terms'],
            'data deletion' => ['marketing.data-deletion'],
        ];
    }

    #[DataProvider('guestPageProvider')]
    public function test_it_renders_for_a_visitor(string $route): void
    {
        $this->get(route($route))->assertOk();
    }

    /**
     * The positioning is "you talk, your CRM updates itself". The old "second
     * brain" line sat in three places — the hero, the page title and the meta
     * description — and the description is the one nobody sees on the page.
     */
    public function test_the_landing_says_the_crm_updates_itself_and_not_second_brain(): void
    {
        $html = $this->get(route('home'))->assertOk()->getContent();
        $text = strip_tags($html);

        $this->assertStringContainsString('Você conversa.', $text);
        $this->assertStringContainsString('Seu CRM se atualiza.', $text);
        $this->assertStringContainsString('<title>AKOP Pro — Você conversa, seu CRM se atualiza</title>', $html);
        $this->assertStringNotContainsStringIgnoringCase('cérebro', $html);
    }

    /**
     * Money on a public page: the annual price is the monthly one for ten
     * months, and the FAQ says "paga 10 meses" from the same variable, so the
     * page cannot quote two different deals. The old per-seat ladder going
     * away is asserted too — it was what the page said for weeks after the
     * pricing had been decided otherwise.
     */
    /**
     * The public pages describe the connection that exists: the direct connection, a
     * linked device, for a WhatsApp Business app and a personal WhatsApp alike
     * (owner, 2026-11-28). The Chrome extension was removed on 2026-10-28 and
     * Embedded Signup no longer connects a new number, so neither may be what a
     * visitor — or a privacy policy — is told happens.
     */
    public function test_the_public_pages_describe_the_linked_device_connection(): void
    {
        $landing = $this->get(route('home'))->assertOk()->getContent();
        $privacy = $this->get(route('marketing.privacy'))->assertOk()->getContent();
        $deletion = $this->get(route('marketing.data-deletion'))->assertOk()->getContent();

        foreach ([$landing, $privacy, $deletion] as $page) {
            $this->assertStringNotContainsStringIgnoringCase('extensão para Chrome', $page);
            $this->assertStringNotContainsString('integração oficial do WhatsApp Business', $page);
        }

        $this->assertStringContainsString('sem precisar de conta no Facebook', $landing);
        $this->assertStringContainsString('O seu WhatsApp conectado como aparelho', $privacy);
        $this->assertStringContainsString('não é oficial do WhatsApp', $privacy);
        $this->assertStringContainsString('WhatsApp conectado como aparelho', $deletion);
    }

    public function test_the_landing_prices_each_plan_monthly_and_annually(): void
    {
        $text = strip_tags($this->get(route('home'))->assertOk()->getContent());

        foreach (['R$99/mês', 'R$990/ano', 'R$179/mês', 'R$1.790/ano', 'R$390/mês', 'R$3.900/ano', '+R$69/mês', '+R$690/ano', 'a partir do 6º', 'paga 10 meses e usa 12'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }

        // The previous ladders: 89 / 157 / +59 from the 3rd, and the 190 bundle of up to 3 numbers.
        foreach (['R$89/mês', 'R$157/mês', 'R$59/mês', 'R$190/mês', 'R$8.900'] as $retired) {
            $this->assertStringNotContainsString($retired, $text);
        }

        $this->assertStringNotContainsString('Pro Equipe', $text);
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

    /**
     * The landing is at `/`, and so is the app: someone already logged in goes
     * to their own profile instead of reading the sales pitch again.
     */
    public function test_the_landing_sends_a_logged_in_user_to_their_profile(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('home'))
            ->assertRedirect(route('profile.show', $user));
    }
}
