<?php

namespace Tests\Feature;

use App\Enums\AgendaEntryKind;
use App\Enums\AgendaEntrySource;
use App\Models\AgendaEntry;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use App\View\Components\Agenda\EntryDetails;
use App\View\Components\Agenda\EntryStatus;
use App\View\Components\Companies\Customers as CompanyCustomers;
use App\View\Components\Companies\Index as CompaniesIndex;
use App\View\Components\Customers\Agenda;
use App\View\Components\Customers\CompanyOptions;
use App\View\Components\Customers\ContactActions;
use App\View\Components\Customers\ConversationInsight;
use App\View\Components\Customers\ConversationShareLinks;
use App\View\Components\Customers\ConversationSharePreview;
use App\View\Components\Customers\CustomerList;
use App\View\Components\Customers\Deals;
use App\View\Components\Customers\FactLine;
use App\View\Components\Customers\Highlights;
use App\View\Components\Customers\IdentityBar;
use App\View\Components\Customers\Recommendation;
use App\View\Components\Customers\Timeline;
use App\View\Components\Organization\HistoryImport;
use App\View\Components\Organization\JoinLink;
use App\View\Components\Organization\MemberList;
use App\View\Components\Organization\NumberList;
use App\View\Components\Profile\EmailAddress;
use App\View\Components\Profile\FollowUps;
use App\View\Components\Profile\HomeAgenda;
use App\View\Components\Profile\OrgBrand;
use App\View\Components\Profile\WhatsappChannel;
use App\View\Components\Profile\WhatsappSetup;
use App\View\Components\Profile\WhatsappSetupEntry;
use App\View\Components\Shared\Conversation as SharedConversation;
use App\View\Components\Whatsapp\ApiLog;
use App\View\Components\Whatsapp\ConnectCard;
use App\View\Components\Whatsapp\MessageLog;
use App\View\Components\Whatsapp\TemplateList;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\Component;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The slot id lives on the component (SLOT_ID) and is injected into the view.
 * If the two sides diverge, the AJAX returns HTML for an id that is not on the
 * page and the list simply stops updating — no error, no exception, nothing in
 * the log. These tests are what makes that divergence loud.
 */
class UpdatableSlotTest extends TestCase
{
    /**
     * These components only ever render inside an organization, and several of
     * them query a tenant table to decide what to show. The test builds them
     * standalone, from unsaved models, so the tenant is stated here instead of
     * being absent — without it those reads are the silent zero-row query
     * `Tenancy::onMissingTenant()` refuses, and the assertions below would be
     * passing against an empty state rather than a rendered one.
     *
     * Unsaved and with an id nothing owns: the point is to have *a* tenant, not
     * a fixture. Nothing here writes.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Tenancy::use(tap(new Organization, fn (Organization $organization) => $organization->id = 1));
    }

    public static function componentProvider(): array
    {
        return [
            'member list' => [fn () => new MemberList(new Collection)],
            'join link' => [fn () => new JoinLink],
            'number list' => [fn () => new NumberList(new Collection)],
            'template list' => [fn () => new TemplateList(new Collection)],
            'api log' => [fn () => new ApiLog],
            'whatsapp connect card' => [fn () => new ConnectCard],
            'whatsapp message log' => [fn () => new MessageLog(new Collection)],
            'customer list' => [fn () => new CustomerList(new Collection)],
            'companies index' => [fn () => new CompaniesIndex(new Collection)],
            'company customers' => [fn () => new CompanyCustomers(tap(new Company, fn (Company $c) => $c->id = 1), new Collection)],
            // An id like its neighbours: the timeline now carries the form
            // that logs a call, and a route needs a customer to point at.
            'customer timeline' => [fn () => new Timeline(tap(new Customer, fn (Customer $c) => $c->id = 1), new Collection)],
            'customer fact line' => [fn () => new FactLine(tap(new Customer, fn (Customer $c) => $c->id = 1))],
            'customer identity bar' => [fn () => new IdentityBar(tap(new Customer, fn (Customer $c) => $c->id = 1))],
            'customer contact actions' => [fn () => new ContactActions(tap(new Customer, fn (Customer $c) => $c->id = 1))],
            'customer company options' => [fn () => new CompanyOptions(tap(new Customer, fn (Customer $c) => $c->id = 1), companies: new Collection)],
            'conversation share preview' => [fn () => new ConversationSharePreview(tap(new Customer, fn (Customer $c) => $c->id = 1))],
            'conversation share links' => [fn () => new ConversationShareLinks(tap(new Customer, fn (Customer $c) => $c->id = 1), links: new Collection)],
            'shared conversation' => [fn () => new SharedConversation],
            'customer agenda' => [fn () => new Agenda(tap(new Customer, fn (Customer $c) => $c->id = 1), new Collection)],
            'customer deals' => [fn () => new Deals(tap(new Customer, fn (Customer $c) => $c->id = 1), new Collection)],
            'customer highlights' => [fn () => new Highlights(tap(new Customer, fn (Customer $c) => $c->id = 1), new Collection)],
            'customer recommendation' => [fn () => new Recommendation(tap(new Customer, fn (Customer $c) => $c->id = 1))],
            'customer conversation insight' => [fn () => new ConversationInsight(tap(new Customer, fn (Customer $c) => $c->id = 1))],
            'whatsapp channel' => [fn () => new WhatsappChannel(tap(new User, fn (User $u) => $u->id = 1))],
            // With the assistant number set: without it the card renders only
            // its empty root, and the id would be asserted on the one branch
            // that has nothing else in it.
            'whatsapp setup' => [function () {
                config()->set('services.whatsapp.assistant.number', '5520999999999');

                return new WhatsappSetup(tap(new User, fn (User $u) => $u->id = 1));
            }],
            'whatsapp setup entry' => [function () {
                config()->set('services.whatsapp.assistant.number', '5520999999999');

                return new WhatsappSetupEntry(tap(new User, fn (User $u) => $u->id = 1));
            }],
            'organization history import' => [fn () => new HistoryImport],
            'profile email' => [fn () => new EmailAddress(tap(new User, fn (User $u) => $u->id = 1))],
            'org brand' => [fn () => new OrgBrand(new Organization, canEdit: true)],
            'follow-up queue' => [fn () => new FollowUps(tap(new User, fn (User $u) => $u->id = 1))],
            'home agenda' => [fn () => new HomeAgenda(
                tap(new User, fn (User $u) => $u->id = 1),
                ['count' => 0, 'items' => new Collection],
                ['count' => 0, 'items' => new Collection],
            )],
            'agenda entry modal' => [function () {
                $customer = tap(new Customer(['name' => 'Joana']), fn (Customer $c) => $c->id = 1)->setRelation('assignedTo', null);
                $entry = tap(new AgendaEntry(['kind' => AgendaEntryKind::Task, 'title' => 'Ligar', 'source' => AgendaEntrySource::Manual]), fn (AgendaEntry $e) => $e->id = 1)
                    ->setRelation('customer', $customer)
                    ->setRelation('interaction', null);

                return new EntryDetails($customer, $entry);
            }],
            'agenda entry status' => [fn () => new EntryStatus(
                new AgendaEntry(['kind' => AgendaEntryKind::Task, 'title' => 'Ligar', 'due_date' => '2020-01-01', 'source' => AgendaEntrySource::Manual]),
            )],
        ];
    }

    /**
     * The element rendered on the page carries the id the component declares.
     */
    #[DataProvider('componentProvider')]
    public function test_it_renders_the_element_with_the_id_the_component_declares(callable $make): void
    {
        /** @var Component $component */
        $component = $make();

        $this->assertStringContainsString(
            'id="'.$component::SLOT_ID.'"',
            Blade::renderComponent($component),
        );
    }

    /**
     * And the slot returned in the JSON points at that same id.
     */
    #[DataProvider('componentProvider')]
    public function test_it_returns_a_slot_id_that_matches_the_rendered_element(callable $make): void
    {
        /** @var Component $component */
        $component = $make();
        $slot = $component->toSlot();

        $this->assertSame($component::SLOT_ID, $slot['id']);
        $this->assertStringContainsString('id="'.$slot['id'].'"', $slot['content']);
    }
}
