<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * What stays put and what scrolls.
 *
 * The top band (Menu, the brand mark, the account) and the
 * breadcrumb row are fixed, and only the page under them scrolls. Two earlier
 * shapes are what this keeps from coming back: the brand mark living in the
 * row and gliding down into it as the page scrolled, and the row being part of
 * the scrolling page, sliding up under the band. Either one is a single
 * misplaced element in the Blade, and nothing but the eye would notice.
 *
 * Asserted on the parsed DOM, not on substrings: "is this inside that" is a
 * question about the tree, and a class string can be present in the wrong
 * place.
 */
class LayoutChromeTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_the_brand_mark_and_menu_live_in_the_fixed_top_band(): void
    {
        $dom = $this->page(route('customers.index'));

        $this->assertCount(1, $dom->query('//header[@id="app-header"]//*[@id="brand-mark"]'));
        $this->assertCount(1, $dom->query('//header[@id="app-header"]//*[@id="menu-toggle-button"]'));
        $this->assertCount(1, $dom->query('//*[@id="brand-mark"]'));
    }

    public function test_only_the_page_under_the_breadcrumb_row_scrolls(): void
    {
        $dom = $this->page(route('customers.index'));

        // The window never scrolls...
        $this->assertStringContainsString('overflow-hidden', $dom->query('//body')->item(0)->getAttribute('class'));

        // ...the row is outside the one thing that does...
        $this->assertCount(1, $dom->query('//*[@data-navbar-row]'));
        $this->assertCount(0, $dom->query('//*[@data-page-scroll]//*[@data-navbar-row]'));

        // ...and the page itself, toast included, is inside it.
        $scroll = $dom->query('//*[@data-page-scroll]')->item(0);
        $this->assertStringContainsString('overflow-y-auto', $scroll->getAttribute('class'));
        $this->assertCount(1, $dom->query('//*[@data-page-scroll]//main//*[@id="toast-container"]'));
    }

    /**
     * A link a customer pasted is one unbroken word, as long as it likes, and
     * it widened the page into a sideways scroll. Customer text reaches the
     * timeline, the summary, the agenda and the side panel, so the rule sits
     * on the body and every page inherits it.
     */
    public function test_a_long_unbroken_word_wraps_instead_of_widening_the_page(): void
    {
        $dom = $this->page(route('customers.index'));

        $this->assertContains('wrap-break-word', explode(' ', $dom->query('//body')->item(0)->getAttribute('class')));
    }

    /**
     * The row and the column under it are centered on the same width.
     *
     * The column is centered inside the scroll container, and its scrollbar
     * takes width the row's box never had: the row sat 1.5px to the right of
     * the content under it. Both reserve the same gutter instead, on the
     * scrolling and the full-height shape alike.
     */
    #[DataProvider('shapes')]
    public function test_the_row_reserves_the_same_scrollbar_gutter_as_the_page(string $route): void
    {
        $dom = $this->page(route($route));

        $scroll = $dom->query('//*[@data-page-scroll]')->item(0)->getAttribute('class');
        $this->assertStringContainsString('[scrollbar-gutter:stable]', $scroll);

        // The agenda has no row at all (`:navbar="false"`), so there is
        // nothing to line up with; its column keeps the gutter regardless.
        if ($route === 'calendar.index') {
            $this->assertSame(0, $dom->query('//*[@data-navbar-row]')->length);

            return;
        }

        $wrapper = $dom->query('//*[@data-navbar-row]/..')->item(0)->getAttribute('class');

        $this->assertStringContainsString('[scrollbar-gutter:stable]', $wrapper);
        $this->assertStringContainsString('overflow-hidden', $wrapper);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function shapes(): array
    {
        return [
            'a page that scrolls' => ['customers.index'],
            'a full-height page' => ['calendar.index'],
        ];
    }

    /**
     * A full-height page scrolls inside its own children, so the container
     * must not scroll as well — two scrollbars, and the board's own would
     * never reach the bottom.
     */
    public function test_a_full_height_page_does_not_scroll_its_container(): void
    {
        $dom = $this->page(route('calendar.index'));

        $class = $dom->query('//*[@data-page-scroll]')->item(0)->getAttribute('class');

        $this->assertStringContainsString('overflow-hidden', $class);
        $this->assertStringNotContainsString('overflow-y-auto', $class);
    }

    /**
     * The header's menus are native popovers, the mechanism x-forms.dropdown
     * uses: the browser opens and closes them, one at a time, and keeps
     * `aria-expanded` on the triggers. They used to run on a private copy of
     * all that in header.js (`data-ak-pop`), which bound itself once, at
     * load, to whatever was in the DOM then.
     */
    public function test_the_header_menus_are_native_popovers(): void
    {
        $dom = $this->page(route('customers.index'));

        foreach (['header-menu' => 2, 'account-popover' => 2] as $id => $triggers) {
            $this->assertCount(1, $dom->query("//*[@id=\"{$id}\"][@popover]"), "#{$id} is not a native popover.");
            $this->assertCount($triggers, $dom->query("//*[@popovertarget=\"{$id}\"]"), "#{$id} lost a trigger.");
        }

        $this->assertCount(0, $dom->query('//*[@data-ak-pop or @data-ak-pop-panel]'));
    }

    /**
     * The background picker's chips are `x-forms.swatch`, the same component
     * an agenda column's colour menu uses — each still carrying the wash
     * header.js reads, the plain one first.
     */
    public function test_the_background_picker_is_a_row_of_swatches(): void
    {
        $dom = $this->page(route('customers.index'));

        $swatches = $dom->query('//*[@id="wash-swatch-row"]/button[@data-wash][@data-selected="false"][@aria-label]');

        $this->assertCount(12, $swatches);
        $this->assertSame('linear-gradient(transparent, transparent)', $swatches->item(0)->getAttribute('data-wash'));
        $this->assertSame('Sem cor', $swatches->item(0)->getAttribute('aria-label'));
        $this->assertStringContainsString('background:', $swatches->item(1)->getAttribute('style'));
    }

    /**
     * The bell used to open three hardcoded notifications — "Aklimar abriu
     * sua proposta pela 2ª vez" — with an unread badge, on every account in
     * production. A mock in the product reads as a fact about somebody's
     * customers. It comes back when something real fills it.
     */
    public function test_there_is_no_notifications_bell_until_something_real_fills_it(): void
    {
        $dom = $this->page(route('customers.index'));

        $this->assertCount(0, $dom->query('//*[@aria-label="Notificações"]'));
        $this->assertCount(0, $dom->query('//*[@id="notification-popover"]'));
    }

    /**
     * `Modal.loadAlert()` returns without a word when `#alert-modal` is not on
     * the page, and every AJAX error goes through it. The marketing layout had
     * none, so a waitlist sign-up the server refused showed nothing at all.
     */
    #[DataProvider('everyLayout')]
    public function test_every_layout_carries_the_alert_modal(string $route, bool $signedIn): void
    {
        if ($signedIn) {
            $this->actingAs(User::factory()->create(['organization_id' => Organization::factory()->create()]));
        }

        $html = $this->get(route($route))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'id="alert-modal"'));
    }

    public static function everyLayout(): array
    {
        return [
            'app' => ['customers.index', true],
            'auth' => ['login.create', false],
            'marketing' => ['home', false],
        ];
    }

    private function page(string $url): DOMXPath
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        $html = $this->actingAs($user)->get($url)->assertOk()->getContent();

        $dom = new DOMDocument;
        // Blade emits SVG and other HTML5 the libxml parser complains about;
        // the tree is still built correctly.
        libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }
}
