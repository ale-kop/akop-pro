<?php

namespace Tests\Feature;

use App\Enums\InteractionType;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * A WhatsApp message's words belong to the person it is attributed to
 * (README, "A message's words are its line owner's").
 *
 * Every test here asserts the words are *absent* from what was sent, never
 * only that a notice is present: the failure this exists to prevent is the
 * text riding along in the response under a notice that looks right.
 */
class PrivateMessageTextTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const WORDS = 'Consigo pagar 40 mil à vista se fechar hoje';

    protected function setUp(): void
    {
        parent::setUp();

        config(['akop.superadmin_domains' => ['akop.pro']]);
    }

    public function test_the_owner_reads_their_own_messages(): void
    {
        [$seller, $customer] = $this->sellerWithCustomer();
        $this->message($customer, $seller, self::WORDS);

        $this->actingAs($seller)
            ->get(route('customers.show', $customer))->customerPanel()
            ->assertOk()
            ->assertSee(self::WORDS)
            ->assertDontSee(Interaction::PRIVATE_TEXT);
    }

    /**
     * Not even the row (owner's decision, 2026-11-10): listed with its words
     * withheld it still said that the conversation exists, when, and how often.
     */
    public function test_an_administrator_sees_neither_the_row_nor_the_words(): void
    {
        [$seller, $customer] = $this->sellerWithCustomer();
        $message = $this->message($customer, $seller, self::WORDS, 'out');
        $admin = User::factory()->admin()->create(['organization_id' => $seller->organization_id]);

        $this->actingAs($admin)
            ->get(route('customers.show', $customer))->customerPanel()
            ->assertOk()
            ->assertDontSee(self::WORDS)
            ->assertDontSee('id="interaction-'.$message->id.'"', false)
            ->assertDontSee('enviada');
    }

    /**
     * A photo says as much as a sentence, so it follows the words: left off the
     * timeline, and refused at the door, because media ids are sequential and
     * leaving it off the page alone would only be a courtesy.
     */
    public function test_an_attachment_is_as_private_as_the_words_beside_it(): void
    {
        Storage::fake('media');

        [$seller, $customer] = $this->sellerWithCustomer();
        $message = $this->message($customer, $seller, '[imagem]');
        $message->addMedia(UploadedFile::fake()->image('foto.png'))->toMediaCollection(Interaction::ATTACHMENTS);
        $attachment = $message->attachment();

        $admin = User::factory()->admin()->create(['organization_id' => $seller->organization_id]);

        $this->actingAs($admin)
            ->get(route('customers.show', $customer))->customerPanel()
            ->assertOk()
            ->assertDontSee('id="interaction-'.$message->id.'"', false)
            ->assertDontSee('foto')
            ->assertDontSee(route('media.show', ['media' => $attachment]));

        $this->get($attachment->showUrl())->assertForbidden();

        $this->actingAs($seller)
            ->get(route('customers.show', $customer))->customerPanel()
            ->assertOk()
            ->assertSee(e($attachment->showUrl()), false);

        $this->get($attachment->showUrl())->assertOk();
    }

    /**
     * The file is cached for a year, so its URL has to name the file and not
     * only the row: ids came round again when the database was rebuilt, and an
     * old `/media/1` went on being drawn in place of the new one.
     */
    public function test_a_link_to_a_file_names_the_file_and_not_only_the_row(): void
    {
        Storage::fake('media');

        [$seller, $customer] = $this->sellerWithCustomer();
        $message = $this->message($customer, $seller, '[imagem]');
        $message->addMedia(UploadedFile::fake()->image('foto.png'))->toMediaCollection(Interaction::ATTACHMENTS);
        $attachment = $message->attachment();

        $this->assertNotEmpty($attachment->uuid);
        $this->assertStringContainsString('v='.$attachment->uuid, $attachment->showUrl());
    }

    /**
     * The one rewrite of a message's owner: rows written while a line was
     * released go back to whoever holds it now, and nothing else moves.
     */
    public function test_messages_written_while_a_line_had_no_owner_go_back_to_its_owner(): void
    {
        [$seller, $customer] = $this->sellerWithCustomer();
        $colleague = User::factory()->create(['organization_id' => $seller->organization_id]);

        Tenancy::useId($seller->organization_id);

        $account = WhatsappAccount::create(['user_id' => $seller->id, 'waba_id' => '1111', 'access_token' => 't']);
        WhatsappNumber::create(['whatsapp_account_id' => $account->id, 'phone_number_id' => 'owned', 'user_id' => $seller->id]);
        WhatsappNumber::create(['whatsapp_account_id' => $account->id, 'phone_number_id' => 'released']);

        $onLine = fn (?User $owner, string $line) => tap($this->message($customer, $owner, self::WORDS), function (Interaction $message) use ($line) {
            $message->update(['metadata' => [...$message->metadata, 'wa_phone_number_id' => $line]]);
        });

        $returned = $onLine(null, 'owned');
        $stillReleased = $onLine(null, 'released');
        $someoneElses = $onLine($colleague, 'owned');
        $noLineNamed = $this->message($customer, null, self::WORDS);

        (require database_path('migrations/2026_11_09_091035_return_ownerless_messages_to_their_line_owner.php'))->up();

        $this->assertSame($seller->id, $returned->fresh()->user_id);
        $this->assertNull($stillReleased->fresh()->user_id);
        $this->assertSame($colleague->id, $someoneElses->fresh()->user_id);
        $this->assertNull($noLineNamed->fresh()->user_id);
    }

    /**
     * The page hands the component its own collection and every AJAX caller
     * renders it again; a decision taken at query time would cover one of
     * them.
     */
    public function test_every_refresh_of_the_timeline_withholds_it_too(): void
    {
        [$seller, $customer] = $this->sellerWithCustomer();
        $message = $this->message($customer, $seller, self::WORDS);
        $colleague = User::factory()->create(['organization_id' => $seller->organization_id]);

        $this->actingAs($colleague);

        $refresh = $this->slots($this->getJson(route('customers.show', $customer))->assertOk());
        $this->assertStringNotContainsString(self::WORDS, $refresh);
        $this->assertStringNotContainsString('id="interaction-'.$message->id.'"', $refresh);

        $logged = $this->slots($this->postJson(route('customers.interactions.store', $customer), [
            'type' => InteractionType::Call->value,
            'content' => 'Liguei e ninguém atendeu',
        ])->assertOk());
        $this->assertStringNotContainsString(self::WORDS, $logged);
        $this->assertStringNotContainsString('id="interaction-'.$message->id.'"', $logged);
        $this->assertStringContainsString('Liguei e ninguém atendeu', $logged);
    }

    public function test_two_owners_under_one_customer_each_read_only_their_own(): void
    {
        [$first, $customer] = $this->sellerWithCustomer();
        $second = User::factory()->create(['organization_id' => $first->organization_id]);

        $this->message($customer, $first, 'Mensagem da linha da Ana');
        $this->message($customer, $second, 'Mensagem da linha do Bruno');

        $this->actingAs($first)->get(route('customers.show', $customer))->customerPanel()
            ->assertSee('Mensagem da linha da Ana')
            ->assertDontSee('Mensagem da linha do Bruno');

        $this->actingAs($second)->get(route('customers.show', $customer))->customerPanel()
            ->assertSee('Mensagem da linha do Bruno')
            ->assertDontSee('Mensagem da linha da Ana');
    }

    public function test_a_message_with_no_owner_is_read_by_nobody(): void
    {
        [$seller, $customer] = $this->sellerWithCustomer();
        $message = $this->message($customer, null, self::WORDS);
        $admin = User::factory()->admin()->create(['organization_id' => $seller->organization_id]);

        foreach ([$seller, $admin] as $viewer) {
            $this->actingAs($viewer)->get(route('customers.show', $customer))->customerPanel()
                ->assertDontSee(self::WORDS)
                ->assertDontSee('id="interaction-'.$message->id.'"', false);
        }
    }

    /**
     * A note somebody logged is that person's account of a call, filed for
     * the team to read — it is not a message, and nothing about it changes.
     */
    public function test_a_note_a_person_logged_stays_visible_to_everybody(): void
    {
        [$seller, $customer] = $this->sellerWithCustomer();
        $colleague = User::factory()->create(['organization_id' => $seller->organization_id]);

        Interaction::withoutGlobalScopes()->create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'user_id' => $seller->id,
            'type' => InteractionType::Call,
            'content' => 'Ligação: pediu desconto de 10%',
            'occurred_at' => now(),
            'metadata' => ['source' => Interaction::SOURCE_MANUAL],
        ]);

        $this->actingAs($colleague)->get(route('customers.show', $customer))->customerPanel()
            ->assertSee('Ligação: pediu desconto de 10%')
            ->assertDontSee(Interaction::PRIVATE_TEXT);
    }

    public function test_the_customer_list_shows_the_last_message_only_to_its_owner(): void
    {
        [$seller, $customer] = $this->sellerWithCustomer(['whatsapp_number' => '5520988880001']);
        $this->message($customer, $seller, self::WORDS);
        $manager = User::factory()->manager()->create(['organization_id' => $seller->organization_id]);

        $this->actingAs($seller)->get(route('customers.index'))->assertSee(self::WORDS);

        $this->actingAs($manager)->get(route('customers.index'))
            ->assertDontSee(self::WORDS)
            ->assertSee('5520988880001');
    }

    /**
     * Unlocking writes is the most a visit can do, and it still does not make
     * the agent the owner of anybody's line — on the customer's page or on the
     * one screen that is the superadmin's own.
     */
    public function test_support_with_writes_unlocked_reads_no_message(): void
    {
        [$seller, $customer] = $this->sellerWithCustomer();
        $message = $this->message($customer, $seller, self::WORDS);
        $agent = $this->superadmin();

        $this->actingAs($agent);
        $this->post(route('superadmin.support.store', ['organizationId' => $seller->organization_id]), [
            'password' => 'password',
        ])->assertRedirect();
        $this->post(route('superadmin.support.writes'))->assertRedirect();

        $this->get(route('customers.show', $customer))->customerPanel()
            ->assertOk()
            ->assertDontSee(self::WORDS)
            ->assertDontSee('id="interaction-'.$message->id.'"', false);

        $log = $this->slots($this->getJson(route('whatsapp.demo.messages.log'))->assertOk());
        $this->assertStringContainsString($customer->name, $log);
        $this->assertStringContainsString(Interaction::PRIVATE_TEXT, $log);
        $this->assertStringNotContainsString(self::WORDS, $log);
    }

    /**
     * The HTML every slot in an AJAX answer carries, decoded — the raw JSON
     * escapes every accent, so a search over it would miss the words even
     * when they are there.
     */
    private function slots(TestResponse $response): string
    {
        return collect($response->json('updatableSlots'))->pluck('content')->implode("\n");
    }

    /**
     * @return array{0: User, 1: Customer}
     */
    private function sellerWithCustomer(array $attributes = []): array
    {
        $seller = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'name' => 'Ana Vendedora',
        ]);

        $customer = Customer::withoutGlobalScopes()->create([
            'organization_id' => $seller->organization_id,
            'assigned_to' => $seller->id,
            'created_by' => $seller->id,
            'name' => 'Marcos Aurélio Pinto',
            ...$attributes,
        ]);

        return [$seller, $customer];
    }

    /**
     * Attributed the way the webhook attributes one: `user_id` is the owner of
     * the line it came through, on both directions.
     */
    private function message(Customer $customer, ?User $owner, string $content, string $direction = 'in'): Interaction
    {
        return Interaction::withoutGlobalScopes()->create([
            'organization_id' => $customer->organization_id,
            'customer_id' => $customer->id,
            'user_id' => $owner?->id,
            'type' => InteractionType::WhatsApp,
            'content' => $content,
            'occurred_at' => now(),
            'metadata' => ['direction' => $direction, 'wa_message_id' => 'wamid.'.uniqid()],
        ]);
    }

    private function superadmin(): User
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'email' => 'suporte@akop.pro',
            'password' => 'password',
        ]);

        $user->forceFill(['is_superadmin' => true])->save();

        Tenancy::forget();

        return $user;
    }
}
