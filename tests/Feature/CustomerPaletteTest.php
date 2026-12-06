<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\DealStage;
use App\Models\Organization;
use App\Models\User;
use App\View\Components\Customers\CustomerList;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The customer list as a command palette: a dialog on any screen
 * (#customer-palette, opened by the menu's "Clientes"), the page on
 * /customers, and the side panel a row opens — the customer's own page
 * content. What the arrows and the preview do is the Vitest suite's
 * (tests/js/customer-palette.test.js); this is what the server sends them.
 */
class CustomerPaletteTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_every_screen_carries_the_dialog_and_a_menu_item_that_opens_it(): void
    {
        $this->signIn();

        $page = $this->get(route('calendar.index'))->assertOk()->getContent();

        $this->assertStringContainsString('<dialog id="customer-palette"', $page);
        $this->assertMatchesRegularExpression(
            '/<a href="'.preg_quote(route('customers.index'), '/').'"[^>]*data-ak-customer-palette-open="'.preg_quote(route('customers.palette'), '/').'"/',
            $page,
        );
    }

    public function test_the_dialog_is_the_palette_and_each_row_opens_the_customer_wide_in_the_panel(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Nexa Consultoria');

        $content = $this->getJson(route('customers.palette'))->assertOk()->json('content');

        $this->assertStringContainsString('data-ak-customer-palette="'.route('customers.index').'"', $content);
        $this->assertStringContainsString('name="filter[search]"', $content);
        $this->assertStringContainsString('name="filter[stage]"', $content);
        $this->assertStringContainsString('id="'.CustomerList::SLOT_ID.'"', $content);

        $row = $this->row($content, $customer);
        $this->assertOpensThePanel($row, $customer);
        $this->assertStringContainsString('data-preview-url="'.route('customers.preview', $customer).'"', $row);
    }

    /**
     * The separator is the first letter with the accent taken off, so Álvaro
     * is listed with Ana — and before her — rather than after Z. A name that
     * starts with a number goes last, under "#".
     */
    public function test_the_list_is_separated_by_the_first_letter_of_each_name(): void
    {
        $user = $this->signIn();
        foreach (['Bruno Alves', '5520987650000', 'Ana Lima', 'Álvaro Dias', 'Zélia Prado'] as $name) {
            $this->customer($user, $name);
        }

        $content = $this->getJson(route('customers.palette'))->assertOk()->json('content');

        $this->assertSeeInOrderIn($content, [
            '>A</div>', 'Álvaro Dias', 'Ana Lima',
            '>B</div>', 'Bruno Alves',
            '>Z</div>', 'Zélia Prado',
            '>#</div>', '5520987650000',
        ]);
    }

    public function test_the_letter_of_a_name(): void
    {
        $this->assertSame('A', CustomerList::letterOf('Ângela'));
        $this->assertSame('C', CustomerList::letterOf('çeleste'));
        $this->assertSame('M', CustomerList::letterOf('🌸 Maria'));
        $this->assertSame('#', CustomerList::letterOf('+55 20 98765-0000'));
        $this->assertSame('#', CustomerList::letterOf(null));
    }

    /**
     * The search is on the server because the list is cut — so the list says
     * where it was cut, or a customer past it reads as one who does not exist.
     */
    public function test_the_list_says_when_it_was_cut_and_not_when_it_is_whole(): void
    {
        $user = $this->signIn();

        // One insert rather than two hundred creates.
        Customer::query()->insert(array_map(fn (int $i) => [
            'organization_id' => $user->organization_id,
            'assigned_to' => $user->id,
            'created_by' => $user->id,
            'name' => 'Cliente '.$i,
            'created_at' => now(),
            'updated_at' => now(),
        ], range(1, CustomerList::LIMIT)));

        // Exactly the cap is the whole list.
        $this->getJson(route('customers.index'))->assertOk()->assertDontSee('Mostrando os primeiros');

        $this->customer($user, 'Um a mais');

        $slot = $this->getJson(route('customers.index'))->assertOk()->json('updatableSlots.0.content');
        $this->assertStringContainsString('Mostrando os primeiros '.CustomerList::LIMIT, $slot);
        $this->assertSame(CustomerList::LIMIT, substr_count($slot, 'id="customer-option-'));
    }

    /** What the stage select in the palette's footer asks: who has a deal on this step. */
    public function test_the_stage_filter_narrows_the_list(): void
    {
        $user = $this->signIn();
        $negotiating = DealStage::where('name', 'Negociando')->sole();

        $customer = $this->customer($user, 'Nexa Consultoria');
        Deal::start($customer, ['title' => 'Plano anual'])->moveTo($negotiating);
        $this->customer($user, 'Zebulom Quixabeira');

        $slot = $this->getJson(route('customers.index', ['filter' => ['stage' => $negotiating->id]]))
            ->assertOk()
            ->json('updatableSlots.0.content');

        $this->assertStringContainsString('Nexa Consultoria', $slot);
        $this->assertStringNotContainsString('Zebulom Quixabeira', $slot);
    }

    /** /customers is the palette itself, with whatever the address asked for already in its fields. */
    public function test_the_page_is_the_palette_with_its_filters_filled_in(): void
    {
        $user = $this->signIn();
        $negotiating = DealStage::where('name', 'Negociando')->sole();
        $this->customer($user, 'Joana');

        $content = $this->get(route('customers.index', ['filter' => ['search' => 'joa', 'stage' => $negotiating->id]]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-ak-customer-palette="'.route('customers.index').'"', $content);
        $this->assertMatchesRegularExpression('/name="filter\[search\]"[^>]*value="joa"/', $content);
        $this->assertMatchesRegularExpression('/<option value="'.$negotiating->id.'" selected/', $content);
    }

    /**
     * A customer's address is not a page of its own: it is the list, with that
     * customer's panel drawn open by the server — what a link pasted into
     * WhatsApp, a notice or a new tab arrives at. Closing the panel takes the
     * bar to /customers (`data-closes-to`).
     */
    public function test_a_customers_address_is_the_list_with_their_panel_open(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Nexa Consultoria');
        $other = $this->customer($user, 'Zebulom Quixabeira');

        $page = $this->get(route('customers.show', $customer))->assertOk();
        $html = $page->getContent();

        $this->assertStringContainsString('<title>Nexa Consultoria</title>', $html);
        $this->assertStringContainsString('data-ak-customer-palette="'.route('customers.index').'"', $html);
        $this->assertMatchesRegularExpression('/<aside id="side-panel"\s+data-size="wide"\s+data-closes-to="'.preg_quote(route('customers.index'), '/').'"/', $html);
        $this->assertDoesNotMatchRegularExpression('/<aside id="side-panel"[^>]*translate-x-full/', $html);

        // What the overlay covers is inert from the first paint, as
        // side-panel.js makes it for a panel it opens.
        $this->assertSame(2, preg_match_all('/data-under-panel\s+inert/', $html));
        $this->assertSame(0, preg_match_all('/data-under-panel\s+inert/', $this->get(route('customers.index'))->getContent()));

        $panel = $page->customerPanel()->getContent();
        $this->assertStringContainsString('id="customer-timeline-slot"', $panel);
        $this->assertStringNotContainsString('customer-option-'.$other->id, $panel);
    }

    /** The hint names the key this keyboard has: ⌘K on a Mac, Ctrl K on Windows and Linux. */
    public function test_the_shortcut_hint_names_this_keyboards_key(): void
    {
        $this->signIn();

        $mac = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15';
        $windows = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

        $this->withHeader('User-Agent', $mac)->get(route('customers.index'))
            ->assertOk()->assertSee('>⌘K</kbd>', false)->assertDontSee('>Ctrl K</kbd>', false);

        $this->withHeader('User-Agent', $windows)->get(route('customers.index'))
            ->assertOk()->assertSee('>Ctrl K</kbd>', false)->assertDontSee('>⌘K</kbd>', false);
    }

    /**
     * The query string of a customer's address is the timeline's — "ver no
     * histórico" carries `filter[around]`, and the timeline's own search is
     * `filter[search]` — so the list under the panel must not read it.
     */
    public function test_the_list_under_a_customers_panel_ignores_the_timelines_filters(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Nexa Consultoria');
        $other = $this->customer($user, 'Zebulom Quixabeira');

        $html = $this->get(route('customers.show', [$customer, 'filter' => ['search' => 'orçamento']]))->assertOk()->getContent();

        $this->assertStringContainsString('id="customer-option-'.$other->id.'"', $html);

        // The panel's own timeline does read it; the palette's field does not.
        $this->assertSame(1, preg_match('/<input[^>]*data-palette-input[^>]*>/', $html, $field));
        $this->assertStringNotContainsString('orçamento', $field[0]);
    }

    /**
     * The panel is the customer: the six sections by their slot ids, both
     * "Nesta página" navs — the rail and the dropdown, one or the other shown
     * by the panel's own width — and its scroll container, which they follow.
     */
    public function test_the_panel_carries_the_customer_and_both_section_navs(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Nexa Consultoria');

        $panel = $this->getJson(route('customers.panel', $customer))->assertOk()->json('content');

        foreach ([
            'customer-recommendation-slot', 'customer-highlights-slot', 'customer-conversation-insight-slot',
            'customer-contexts-slot', 'customer-agenda-slot', 'customer-activity',
        ] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $panel);
            // Once in the rail, once in the dropdown.
            $this->assertSame(2, substr_count($panel, 'data-section-link="'.$id.'"'));
        }
        $this->assertStringContainsString('id="customer-timeline-slot"', $panel);

        $this->assertStringContainsString('data-panel-scroll', $panel);
        $this->assertStringContainsString('data-ak-section-nav', $panel);
        $this->assertStringContainsString('id="section-nav-menu-panel"', $panel);
        $this->assertStringContainsString('data-ak-panel-close', $panel);
        $this->assertStringContainsString('data-ak-copy-text="'.route('customers.show', $customer).'"', $panel);
    }

    /**
     * The pill stands in for the rail, so it hides where the rail shows: by
     * the panel's own width in a customer (the `panel` container), by the
     * window's on the organization page, which shares the two navs. One rule
     * for both would leave one of them showing the two at once.
     *
     * In a customer it sits in the panel's header — before the scroll
     * container, so it is never scrolled away or drawn over the content.
     */
    public function test_the_section_pill_sits_in_the_panels_header_and_hides_where_its_rail_shows(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Nexa Consultoria');

        $panel = $this->getJson(route('customers.panel', $customer))->assertOk()->json('content');
        $this->assertStringContainsString('class="inline-flex @4xl/panel:hidden"', $panel);
        $this->assertStringContainsString('class="hidden @4xl/panel:block"', $panel);
        $this->assertLessThan(strpos($panel, 'data-panel-scroll'), strpos($panel, 'id="section-nav-menu-panel"'));
        $this->assertGreaterThan(strpos($panel, 'data-ak-panel-close'), strpos($panel, 'data-panel-scroll'));
        $this->assertStringNotContainsString('sticky top-[20px] z-10', $panel);

        // The container the queries above are measured against.
        $html = $this->get(route('customers.show', $customer))->assertOk()->getContent();
        $this->assertStringContainsString('<div data-panel-content class="@container/panel', $html);

        $admin = User::factory()->admin()->create(['organization_id' => $user->organization_id]);
        $page = $this->actingAs($admin)->get(route('organization.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/class="sticky top-\[20px\] z-10 xl:hidden"/', $page);
        $this->assertStringContainsString('id="section-nav-menu-page"', $page);
        $this->assertStringNotContainsString('id="section-nav-menu-panel"', $page);
    }

    /** Every customer link in the app opens the panel where it was pressed, not a page. */
    public function test_a_customer_named_elsewhere_opens_in_the_panel(): void
    {
        $user = $this->signIn();
        $customer = $this->customer($user, 'Nexa Consultoria');
        $company = Company::create(['name' => 'Nexa Holding']);
        $customer->forceFill(['company_id' => $company->id])->save();

        $page = $this->get(route('companies.show', $company))->assertOk()->getContent();

        $this->assertSame(1, preg_match('/<a href="'.preg_quote(route('customers.show', $customer), '/').'"[^>]*>/', $page, $link));
        $this->assertOpensThePanel($link[0], $customer);
    }

    public function test_the_panel_refuses_a_customer_from_another_organization(): void
    {
        $this->signIn();
        $otherOwner = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $stranger = Customer::withoutGlobalScopes()->create([
            'organization_id' => $otherOwner->organization_id,
            'assigned_to' => $otherOwner->id,
            'created_by' => $otherOwner->id,
            'name' => 'Fora da organização',
        ]);

        $this->getJson(route('customers.panel', $stranger))->assertNotFound();
    }

    private function assertOpensThePanel(string $tag, Customer $customer): void
    {
        $this->assertStringContainsString('href="'.route('customers.show', $customer).'"', $tag);
        $this->assertStringContainsString('data-ak-panel-url="'.route('customers.panel', $customer).'"', $tag);
        $this->assertStringContainsString('data-ak-panel-size="wide"', $tag);
        $this->assertStringContainsString('data-ak-panel-href="'.route('customers.show', $customer).'"', $tag);
    }

    private function row(string $content, Customer $customer): string
    {
        $this->assertSame(1, preg_match('/<a\s[^>]*id="customer-option-'.$customer->id.'"[^>]*>/s', $content, $match));

        return $match[0];
    }

    private function assertSeeInOrderIn(string $content, array $needles): void
    {
        $position = 0;
        foreach ($needles as $needle) {
            $found = strpos($content, $needle, $position);
            $this->assertNotFalse($found, "'{$needle}' is missing, or out of order.");
            $position = $found + strlen($needle);
        }
    }

    private function signIn(): User
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        $this->actingAs($user);

        return $user;
    }

    private function customer(User $owner, string $name): Customer
    {
        return Customer::withoutGlobalScopes()->create([
            'organization_id' => $owner->organization_id,
            'assigned_to' => $owner->id,
            'created_by' => $owner->id,
            'name' => $name,
        ]);
    }
}
