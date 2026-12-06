<?php

namespace Tests\Feature;

use App\Enums\CustomerKind;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use App\View\Components\Customers\ContactActions;
use App\View\Components\Customers\IdentityBar;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Concerns\AssertsWhatsAppLinks;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The customer's name in the panel's header once it has scrolled away, the
 * details it drops down, and the WhatsApp chat beside the name.
 *
 * What scrolls and folds is customer-identity.js's (tests/js); this is what
 * the server has to draw for it, and what it has to send back after an edit
 * so the header never repeats a value from before it.
 */
class CustomerIdentityBarTest extends TestCase
{
    use AssertsWhatsAppLinks;
    use RefreshesTenantDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['organization_id' => Organization::factory()->create(), 'name' => 'Rafael Souza']);
        $this->actingAs($this->user);
    }

    public function test_the_header_holds_the_name_and_the_details_for_the_script(): void
    {
        $customer = $this->customer([
            'name' => 'Marina Okada',
            'job_title' => 'Diretora de Operações',
            'whatsapp_number' => '5520987654321',
            'email' => 'marina@grupoventura.example',
        ]);

        $panel = $this->getJson(route('customers.panel', $customer))->assertOk()->json('content');
        $header = $this->element($panel, '[data-ak-identity]');

        $this->assertSame('false', $header->getAttribute('data-stuck'));
        $this->assertSame('false', $header->getAttribute('data-open'));
        $this->assertStringContainsString('group/identity', $header->getAttribute('class'));

        // In the header, outside what scrolls.
        $bar = $header->querySelector('#'.IdentityBar::SLOT_ID);
        $this->assertNotNull($bar);
        $this->assertStringContainsString('Marina Okada', $bar->querySelector('[data-identity-toggle]')->textContent);
        $this->assertSame('customer-identity-details', $bar->querySelector('[data-identity-toggle]')->getAttribute('aria-controls'));

        $details = $bar->querySelector('#customer-identity-details')->textContent;
        foreach (['Diretora de Operações', '+55 20 98765-4321', 'marina@grupoventura.example', 'Rafael Souza'] as $fact) {
            $this->assertStringContainsString($fact, $details);
        }
        // Read-only: empty fields are left out rather than offered.
        $this->assertStringNotContainsString('LinkedIn', $details);
        $this->assertNull($bar->querySelector('[data-ak-inline-edit]'));

        // What tells the script the name has scrolled away.
        $this->assertNotNull($this->element($panel, '[data-panel-scroll] [data-identity-anchor]'));
    }

    public function test_the_chat_and_the_link_sit_beside_the_name_and_not_in_the_header(): void
    {
        $customer = $this->customer(['name' => 'Marina Okada', 'whatsapp_number' => '5520987654321']);

        $panel = $this->getJson(route('customers.panel', $customer))->assertOk()->json('content');

        $actions = $this->element($panel, '[data-identity-anchor] #'.ContactActions::SLOT_ID);
        $chat = $actions->querySelector('a[href="https://wa.me/5520987654321"]');
        $this->assertNotNull($chat);
        $this->assertSame('Abrir conversa no WhatsApp', $chat->getAttribute('aria-label'));
        $this->assertNotNull($actions->querySelector('[data-ak-copy-text="'.route('customers.show', $customer).'"]'));

        // The header's actions keep only what has to be there: the section
        // pill and the ×. Everything else in it is the name and its details.
        $header = $this->element($panel, '[data-ak-identity]');
        foreach ($header->querySelectorAll('[data-ak-copy-text], a[href*="wa.me"]') as $inHeader) {
            $this->assertNotNull($inHeader->closest('#customer-identity-details'), 'A link or a chat in the header bar itself.');
        }

        $this->assertWhatsAppLinksOpenElsewhere($panel, atLeast: 2);
    }

    public function test_no_number_no_chat(): void
    {
        $customer = $this->customer(['name' => 'Sem Número']);

        $panel = $this->getJson(route('customers.panel', $customer))->assertOk()->json('content');

        $this->assertStringNotContainsString('wa.me', $panel);
        $this->assertStringNotContainsString('Abrir conversa no WhatsApp', $panel);
    }

    public function test_a_colleague_thread_gets_the_name_and_no_chat(): void
    {
        Tenancy::useId($this->user->organization_id);
        $colleague = User::factory()->create(['organization_id' => $this->user->organization_id, 'name' => 'Pedro Lima']);
        $thread = Customer::withoutGlobalScope(Customer::THREADS_SCOPE)->create([
            'kind' => CustomerKind::Colleague,
            'assigned_to' => $this->user->id,
            'created_by' => $this->user->id,
            'colleague_user_id' => $colleague->id,
            'name' => 'Pedro Lima',
            'whatsapp_number' => '5520987650002',
        ]);

        $page = $this->get(route('customers.show', $thread))->assertOk()->customerPanel()->getContent();

        $bar = $this->element($page, '#'.IdentityBar::SLOT_ID);
        $this->assertStringContainsString('Pedro Lima', $bar->textContent);
        $this->assertStringContainsString('Conversa com um colega', $bar->textContent);
        $this->assertStringNotContainsString('wa.me', $page);
    }

    public function test_an_edit_sends_back_the_header_and_the_chat_link(): void
    {
        $customer = $this->customer(['name' => 'Marina Okada', 'whatsapp_number' => '5520987654321']);

        $slots = collect($this->patchJson(route('customers.update', $customer), ['whatsapp_number' => '+55 20 91234-5678'])
            ->assertOk()->json('updatableSlots'))->keyBy('id');

        $this->assertStringContainsString('+55 20 91234-5678', $slots[IdentityBar::SLOT_ID]['content']);
        $this->assertStringContainsString('https://wa.me/5520912345678', $slots[ContactActions::SLOT_ID]['content']);
        $this->assertStringNotContainsString('5520987654321', $slots[ContactActions::SLOT_ID]['content']);

        $renamed = collect($this->patchJson(route('customers.update', $customer), ['name' => 'Marina O. Prado'])
            ->assertOk()->json('updatableSlots'))->keyBy('id');
        $this->assertStringContainsString('Marina O. Prado', $renamed[IdentityBar::SLOT_ID]['content']);
    }

    public function test_attaching_a_company_sends_back_the_header(): void
    {
        $customer = $this->customer(['name' => 'Marina Okada']);
        Tenancy::useId($this->user->organization_id);
        $company = Company::create(['name' => 'Grupo Ventura']);

        $slots = collect($this->putJson(route('customers.company.update', [$customer, $company]))
            ->assertOk()->json('updatableSlots'))->keyBy('id');

        $this->assertStringContainsString('Grupo Ventura', $slots[IdentityBar::SLOT_ID]['content']);
    }

    private function customer(array $attributes): Customer
    {
        return Customer::withoutGlobalScopes()->create([
            'organization_id' => $this->user->organization_id,
            'assigned_to' => $this->user->id,
            'created_by' => $this->user->id,
            ...$attributes,
        ]);
    }

    private function element(string $html, string $selector): Element
    {
        $element = HTMLDocument::createFromString('<!doctype html><body>'.$html, LIBXML_NOERROR)->querySelector($selector);
        $this->assertNotNull($element, "Nothing matches {$selector}.");

        return $element;
    }
}
