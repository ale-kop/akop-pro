<?php

namespace Tests\Feature;

use App\Actions\Auth\MagicLoginLink;
use App\Actions\Auth\RevokeSessions;
use App\Http\Controllers\Auth\MagicLoginController;
use App\Jobs\SendAccessNotice;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The one-time link the WhatsApp sign-up ends with.
 *
 * It is a bearer credential in a thread that can be forwarded, so the file is
 * mostly about what it cannot do: sign anybody in on a GET, work twice, outlive
 * fifteen minutes, outlive the handset it was sent to, or walk past the
 * hardened mode.
 */
class MagicLoginLinkTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const HANDSET = '5520988880001';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function test_the_link_signs_the_person_in_through_the_button(): void
    {
        $user = $this->account();
        $url = app(MagicLoginLink::class)->issue($user);

        $this->get($url)
            ->assertOk()
            ->assertSee('Olá, Ana!')
            ->assertSee(route('login.link.store', ['token' => $this->token($url)]), false);

        $this->assertGuest();

        $this->postJson(route('login.link.store', ['token' => $this->token($url)]))
            ->assertOk()
            ->assertJsonPath('redirect', route('profile.show', $user));

        $this->assertAuthenticatedAs($user);

        // Announced on the handset with the word that ends it, like every
        // handset sign-in.
        Queue::assertPushed(SendAccessNotice::class, fn (SendAccessNotice $job) => $job->userId === $user->id
            && $job->text === SendAccessNotice::SIGNED_IN);
    }

    public function test_the_link_returns_to_the_page_that_asked_for_it(): void
    {
        $user = $this->account();
        $wanted = route('calendar.index', ['semana' => '2026-11-09']);

        $this->get($wanted)->assertRedirect(route('login.create'));

        $url = app(MagicLoginLink::class)->issue($user);

        $this->postJson(route('login.link.store', ['token' => $this->token($url)]))
            ->assertOk()
            ->assertJsonPath('redirect', $wanted);
    }

    /**
     * An attachment the timeline lazy-loads after the session lapsed is a GET
     * behind `auth` too; remembered as the page to return to, it would make
     * the next sign-in open a bare image.
     */
    public function test_an_image_requested_without_a_session_is_not_the_page_to_return_to(): void
    {
        $user = $this->account();

        $this->get(route('calendar.index'), ['Sec-Fetch-Dest' => 'image'])
            ->assertRedirect(route('login.create'));

        $url = app(MagicLoginLink::class)->issue($user);

        $this->postJson(route('login.link.store', ['token' => $this->token($url)]))
            ->assertOk()
            ->assertJsonPath('redirect', route('profile.show', $user));
    }

    /**
     * A WhatsApp preview, a scanner or a forward fetches the page — and must
     * spend nothing, or the person's own tap would find the link already used.
     */
    public function test_opening_the_link_spends_nothing(): void
    {
        $user = $this->account();
        $url = app(MagicLoginLink::class)->issue($user);

        $this->get($url)->assertOk();
        $this->get($url)->assertOk();

        $this->assertGuest();

        $this->postJson(route('login.link.store', ['token' => $this->token($url)]))->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_link_works_once(): void
    {
        $user = $this->account();
        $url = app(MagicLoginLink::class)->issue($user);
        $store = route('login.link.store', ['token' => $this->token($url)]);

        $this->postJson($store)->assertOk();

        Auth::logout();
        $this->app['auth']->forgetGuards();

        $this->postJson($store)
            ->assertOk()
            ->assertJsonPath('redirect', route('login.create'))
            ->assertSessionHas('status', MagicLoginController::EXPIRED);

        $this->assertGuest();

        $this->get($url)->assertRedirect(route('login.create'));
    }

    public function test_the_link_expires(): void
    {
        $user = $this->account();
        $url = app(MagicLoginLink::class)->issue($user);

        $this->travel(MagicLoginLink::TTL_MINUTES + 1)->minutes();

        $this->get($url)
            ->assertRedirect(route('login.create'))
            ->assertSessionHas('status', MagicLoginController::EXPIRED);

        $this->postJson(route('login.link.store', ['token' => $this->token($url)]))
            ->assertJsonPath('redirect', route('login.create'));

        $this->assertGuest();
    }

    /**
     * The link answers for the handset it was sent to. Unpaired since — the
     * phone was lost — it opens nothing.
     */
    public function test_the_link_dies_with_the_handset(): void
    {
        $user = $this->account();
        $url = app(MagicLoginLink::class)->issue($user);

        $user->forceFill(['whatsapp_number' => null, 'whatsapp_verified_at' => null])->save();

        $this->get($url)->assertRedirect(route('login.create'));
        $this->postJson(route('login.link.store', ['token' => $this->token($url)]))
            ->assertJsonPath('redirect', route('login.create'));

        $this->assertGuest();
    }

    public function test_a_removed_member_cannot_use_it(): void
    {
        $user = $this->account();
        $url = app(MagicLoginLink::class)->issue($user);

        $user->delete();

        $this->postJson(route('login.link.store', ['token' => $this->token($url)]))
            ->assertJsonPath('redirect', route('login.create'));

        $this->assertGuest();
    }

    /**
     * The hardened mode is password *and* handset; a link from the chat is the
     * handset alone.
     */
    public function test_the_hardened_mode_is_never_signed_in_by_link(): void
    {
        $user = $this->account(['password' => 'senha-forte-123']); // gitleaks:allow (test password)
        $user->forceFill(['whatsapp_two_factor' => true])->save();

        $url = app(MagicLoginLink::class)->issue($user);

        $this->postJson(route('login.link.store', ['token' => $this->token($url)]))
            ->assertJsonPath('redirect', route('login.create'));

        $this->assertGuest();
        Queue::assertNotPushed(SendAccessNotice::class);
    }

    /**
     * `ENCERRAR` is the word every sign-in message offers. A link forwarded
     * before it was sent must not outlive it.
     */
    public function test_ending_the_sessions_kills_a_link_not_yet_used(): void
    {
        $user = $this->account();
        $before = $this->token(app(MagicLoginLink::class)->issue($user));

        $this->travel(1)->seconds();
        app(RevokeSessions::class)->handle($user->refresh());
        $this->travel(1)->seconds();

        $after = $this->token(app(MagicLoginLink::class)->issue($user->refresh()));

        $this->get(route('login.link.show', ['token' => $before]))->assertRedirect(route('login.create'));
        $this->postJson(route('login.link.store', ['token' => $before]))
            ->assertJsonPath('redirect', route('login.create'));
        $this->assertGuest();

        // A link issued afterwards is the person signing in again, and works.
        $this->postJson(route('login.link.store', ['token' => $after]))->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_made_up_token_opens_nothing(): void
    {
        $this->account();

        $token = str_repeat('a', 48);

        $this->get(route('login.link.show', ['token' => $token]))->assertRedirect(route('login.create'));
        $this->postJson(route('login.link.store', ['token' => $token]))
            ->assertJsonPath('redirect', route('login.create'));

        $this->assertGuest();
    }

    private function account(array $attributes = []): User
    {
        $user = User::factory()->create($attributes + [
            'organization_id' => Organization::factory()->create(),
            'name' => 'Ana Souza',
            'password' => null,
            'whatsapp_number' => self::HANDSET,
            'whatsapp_verified_at' => now(),
        ]);

        Auth::logout();
        Tenancy::forget();

        return $user;
    }

    private function token(string $url): string
    {
        return basename(parse_url($url, PHP_URL_PATH));
    }
}
