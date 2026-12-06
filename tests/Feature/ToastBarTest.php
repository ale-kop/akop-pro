<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The toast is a bar docked under the navbar, not a card in the corner.
 *
 * What is asserted here is the wiring nothing else would notice breaking. The
 * tone classes are written into `data-tone-*` in the template precisely so
 * Tailwind can see them in a scanned file — assembled in JS they would be
 * purged from the stylesheet and every toast would render colourless, with no
 * error anywhere and a passing test suite.
 */
class ToastBarTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_it_docks_under_the_navbar_and_spans_the_content_column(): void
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        $html = $this->actingAs($user)->get(route('customers.index'))->assertOk()->getContent();

        $this->assertStringContainsString('id="toast-container"', $html);

        // `top-0` of the page's scroll container, which starts under the
        // breadcrumb row; `-mx-card` cancels main's own padding so the bar
        // reaches the container's edges rather than the viewport's.
        $this->assertStringContainsString('-mx-card sticky top-0', $html);
    }

    public function test_every_tone_is_declared_where_tailwind_can_see_it(): void
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        $html = $this->actingAs($user)->get(route('customers.index'))->assertOk()->getContent();

        foreach ([
            'success' => 'bg-good-soft border-good-line text-good-ink',
            'error' => 'bg-bad-soft border-bad-line text-bad-ink',
            'warning' => 'bg-hot-soft border-hot-line text-hot-ink',
            'info' => 'bg-accent-soft border-accent-line text-accent-ink',
        ] as $type => $classes) {
            $this->assertStringContainsString(
                'data-tone-'.$type.'="'.$classes.'"',
                $html,
                "O tom \"{$type}\" precisa estar escrito no Blade — montado em JS, o Tailwind remove essas classes do CSS.",
            );
        }
    }

    /**
     * Sign-in and the landing page have no navbar to dock under, so they get
     * the same bar pinned to the top of the viewport instead of a second copy
     * of the markup.
     */
    public function test_the_pages_without_a_navbar_get_the_standalone_bar(): void
    {
        $html = $this->get(route('login.create'))->assertOk()->getContent();

        $this->assertStringContainsString('id="toast-container"', $html);
        $this->assertStringContainsString('fixed inset-x-0 top-0', $html);
        $this->assertStringNotContainsString('-mx-card sticky top-0', $html);
    }
}
