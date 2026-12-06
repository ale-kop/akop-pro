<?php

namespace Tests\Feature;

use App\Enums\InteractionType;
use App\Models\ConversationShare;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\SuperadminAuditLog;
use App\Models\User;
use App\Services\Customers\ConversationSharing;
use App\Support\Superadmin\SupportSession;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * A line's owner sharing a selection of their own messages — the one way
 * somebody else reads a message's words (README, "A message's words are its
 * line owner's").
 *
 * Most of what is asserted here is what a link must *not* do: hold another
 * owner's line, grow after it was issued, keep words its sender took back,
 * outlive its owner, touch the visitor's session, or leave its token in a
 * record somebody else reads.
 */
class ConversationShareTest extends TestCase
{
    use RefreshesTenantDatabase;

    private User $owner;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        config(['akop.superadmin_domains' => ['akop.pro']]);

        $this->travelTo(now()->setTime(12, 0));

        $this->owner = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'name' => 'Ana Vendedora',
        ]);

        $this->customer = $this->customerNamed('Marcos Aurélio Pinto');
    }

    // ---------------------------------------------------------------- issuing

    public function test_only_somebody_who_owns_messages_here_is_offered_sharing(): void
    {
        $this->message($this->owner, 'Oi');
        $admin = User::factory()->admin()->create(['organization_id' => $this->owner->organization_id]);

        $this->actingAs($this->owner)->get(route('customers.show', $this->customer))->customerPanel()
            ->assertSee('Compartilhar conversa');

        $this->actingAs($admin)->get(route('customers.show', $this->customer))->customerPanel()
            ->assertDontSee('Compartilhar conversa');
        $this->actingAs($admin)->getJson(route('customers.shares.create', $this->customer))
            ->assertForbidden();
        $this->actingAs($admin)->postJson(route('customers.shares.preview', $this->customer), $this->period())
            ->assertForbidden();
    }

    public function test_the_preview_holds_only_the_owners_own_whatsapp_words_in_the_period(): void
    {
        $colleague = User::factory()->create(['organization_id' => $this->owner->organization_id]);

        $this->message($this->owner, 'Recebida no período');
        $this->message($this->owner, 'Enviada no período', direction: 'out');
        $this->message($this->owner, 'Antes do período', at: now()->subDays(30));
        $this->message($colleague, 'Da linha de um colega');
        $this->message($this->owner, '[mensagem apagada]', metadata: ['revoked_at' => now()->toIso8601String()]);
        $this->message($this->owner, '[áudio]', metadata: ['type' => 'audio', 'transcription' => ['status' => 'pending']]);
        Interaction::create([
            'customer_id' => $this->customer->id,
            'user_id' => $this->owner->id,
            'type' => InteractionType::Note,
            'content' => 'Uma nota escrita à mão',
            'occurred_at' => now(),
            'metadata' => ['source' => Interaction::SOURCE_MANUAL],
        ]);

        $preview = $this->slots($this->actingAs($this->owner)
            ->postJson(route('customers.shares.preview', $this->customer), $this->period())
            ->assertOk());

        $this->assertStringContainsString('Recebida no período', $preview);
        $this->assertStringContainsString('Enviada no período', $preview);
        $this->assertStringContainsString('2 mensagens vão no link', $preview);
        foreach (['Antes do período', 'Da linha de um colega', '[mensagem apagada]', '[áudio]', 'Uma nota escrita à mão'] as $absent) {
            $this->assertStringNotContainsString($absent, $preview);
        }
    }

    /**
     * Refused rather than cut: a link holding the first 500 of 600 would look,
     * to the owner, like the conversation they chose.
     */
    public function test_a_period_past_the_maximum_is_refused_not_cut(): void
    {
        Tenancy::useId($this->owner->organization_id);

        DB::table('interactions')->insert(collect(range(1, ConversationSharing::MAX_MESSAGES + 1))->map(fn (int $i) => [
            'organization_id' => $this->owner->organization_id,
            'customer_id' => $this->customer->id,
            'user_id' => $this->owner->id,
            'type' => InteractionType::WhatsApp->value,
            'content' => "Mensagem {$i}",
            'occurred_at' => now()->subMinutes($i),
            'metadata' => json_encode(['direction' => 'in']),
            'created_at' => now(),
            'updated_at' => now(),
        ])->all());

        $this->actingAs($this->owner)
            ->postJson(route('customers.shares.preview', $this->customer), $this->period())
            ->assertStatus(422)
            ->assertJsonPath('message', 'São mais de '.ConversationSharing::MAX_MESSAGES.' mensagens nesse período. Escolha um período menor.');
    }

    /**
     * What is shared is what was on the owner's screen: a transcript that
     * arrived between the preview and the click does not ride along.
     */
    public function test_words_that_changed_after_the_preview_are_not_issued(): void
    {
        $kept = $this->message($this->owner, 'Pode mandar a proposta');
        $changed = $this->message($this->owner, '[áudio]', metadata: ['type' => 'audio']);
        $items = $this->itemsFor($kept, $changed);

        $changed->update(['content' => 'Consigo pagar 40 mil à vista']);

        $url = $this->issue($items);

        $opened = $this->slots($this->open($url));
        $this->assertStringContainsString('Pode mandar a proposta', $opened);
        $this->assertStringNotContainsString('40 mil', $opened);
        $this->assertSame([$kept->id], collect(ConversationShare::first()->items)->pluck('id')->all());
    }

    public function test_the_token_is_shown_once_and_only_its_hash_is_kept(): void
    {
        $url = $this->issue($this->itemsFor($this->message($this->owner, 'Oi')));
        $token = $this->tokenOf($url);

        $share = ConversationShare::first();

        $this->assertSame(hash('sha256', $token), $share->token_hash);
        $this->assertStringNotContainsString($token, json_encode($share->getAttributes()));

        // The owner's list shows the link without its address.
        $list = $this->slots($this->actingAs($this->owner)->getJson(route('customers.shares.create', $this->customer)), 'content');
        $this->assertStringContainsString('Seus links ativos', $list);
        $this->assertStringNotContainsString($token, $list);
    }

    // ---------------------------------------------------------------- opening

    /**
     * The GET is what a link preview, a scanner or an untapped forward
     * fetches, so it names who shared and until when, and no words.
     */
    public function test_opening_the_link_shows_no_words_until_the_button_is_pressed(): void
    {
        $url = $this->issue($this->itemsFor($this->message($this->owner, 'Fechado, pode faturar')));

        $this->app['auth']->forgetGuards();
        auth()->logout();
        Tenancy::forget();

        $this->get($url)
            ->assertOk()
            ->assertSee('Ana compartilhou mensagens com você')
            ->assertDontSee('Fechado, pode faturar')
            ->assertDontSee('Marcos Aurélio Pinto')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Cache-Control', 'no-store, private');

        $opened = $this->open($url)->assertOk();
        $this->assertStringContainsString('Fechado, pode faturar', $this->slots($opened));
        $this->assertStringContainsString('Conversa com Marcos Aurélio Pinto', $this->slots($opened));
        $this->assertStringContainsString('no-store', (string) $opened->headers->get('Cache-Control'));
    }

    public function test_an_edit_or_a_deletion_after_issuing_drops_the_row_and_says_so_while_a_receipt_does_not(): void
    {
        $edited = $this->message($this->owner, 'Vou pensar', direction: 'out');
        $read = $this->message($this->owner, 'Segue a proposta', direction: 'out');
        $url = $this->issue($this->itemsFor($edited, $read));

        $edited->update(['content' => 'Fechado!', 'metadata' => [...$edited->metadata, 'edited_at' => now()->toIso8601String()]]);
        $read->update(['metadata' => [...$read->metadata, 'wa_status' => 'read']]);

        $opened = $this->slots($this->open($url));

        $this->assertStringContainsString('Segue a proposta', $opened);
        $this->assertStringNotContainsString('Vou pensar', $opened);
        $this->assertStringNotContainsString('Fechado!', $opened);
        $this->assertStringContainsString('Algumas mensagens foram alteradas ou apagadas', $opened);
    }

    public function test_later_messages_and_another_owners_never_join_a_link(): void
    {
        $url = $this->issue($this->itemsFor($this->message($this->owner, 'A primeira')));

        $this->message($this->owner, 'Uma mensagem nova');
        $this->message(User::factory()->create(['organization_id' => $this->owner->organization_id]), 'Da linha de um colega');

        $opened = $this->slots($this->open($url));

        $this->assertStringContainsString('A primeira', $opened);
        $this->assertStringNotContainsString('Uma mensagem nova', $opened);
        $this->assertStringNotContainsString('Da linha de um colega', $opened);
    }

    public function test_expiry_ends_the_link(): void
    {
        $url = $this->issue($this->itemsFor($this->message($this->owner, 'Oi')));

        $this->travel(ConversationShare::TTL_HOURS)->hours();
        $this->travel(1)->minutes();

        $this->assertUnavailable($url);
    }

    public function test_revoking_ends_the_link_and_only_its_owner_may_revoke(): void
    {
        $url = $this->issue($this->itemsFor($this->message($this->owner, 'Oi')));
        $share = ConversationShare::first();
        $admin = User::factory()->admin()->create(['organization_id' => $this->owner->organization_id]);

        $this->actingAs($admin)
            ->deleteJson(route('customers.shares.destroy', [$this->customer, $share]))
            ->assertForbidden();
        $this->assertStringContainsString('Oi', $this->slots($this->open($url)));

        $this->actingAs($this->owner)
            ->deleteJson(route('customers.shares.destroy', [$this->customer, $share]))
            ->assertOk();

        $this->assertUnavailable($url);
    }

    /**
     * Removing a member (and so moving one, which goes through the same
     * removal) ends their links with no hook of its own: the owner is read as
     * a live member on every request.
     */
    public function test_the_owners_removal_ends_the_link(): void
    {
        $url = $this->issue($this->itemsFor($this->message($this->owner, 'Oi')));

        $this->owner->delete();

        $this->assertUnavailable($url);
    }

    /**
     * Nothing is written to the session, so a second link cannot replace the
     * first one's conversation in another tab.
     */
    public function test_two_links_stay_independent(): void
    {
        $first = $this->issue($this->itemsFor($this->message($this->owner, 'Conversa do Marcos')));

        $other = $this->customerNamed('Joana Prado');
        $second = $this->issue($this->itemsFor($this->message($this->owner, 'Conversa da Joana', customer: $other)), $other);

        $this->assertStringContainsString('Conversa da Joana', $this->slots($this->open($second)));
        $this->assertStringContainsString('Conversa do Marcos', $this->slots($this->open($first)));
        $this->assertStringNotContainsString('Conversa da Joana', $this->slots($this->open($first)));
    }

    /**
     * A member of another organization reads the link and stays exactly who
     * they were: their own tenant is restored, and nothing of the owner's
     * organization becomes reachable.
     */
    public function test_a_member_of_another_organization_reads_it_and_gains_nothing(): void
    {
        $url = $this->issue($this->itemsFor($this->message($this->owner, 'Oi de Marcos')));

        $stranger = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        $this->actingAs($stranger);

        $this->assertStringContainsString('Oi de Marcos', $this->slots($this->open($url)));

        $this->get(route('customers.show', $this->customer))->assertNotFound();
        $this->assertSame($stranger->organization_id, Tenancy::current()?->id);
    }

    /**
     * A support agent in a read-only visit can read a link somebody sent them
     * without unlocking writes, stays in the visit, and the audit row it
     * leaves keeps the path and the payload's keys — never the token.
     */
    public function test_a_support_visit_opens_it_read_only_and_the_token_stays_out_of_the_audit_log(): void
    {
        $url = $this->issue($this->itemsFor($this->message($this->owner, 'Mensagem compartilhada')));
        $token = $this->tokenOf($url);

        $visited = Organization::factory()->create();
        $agent = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'email' => 'suporte@akop.pro',
            'password' => 'password',
        ]);
        $agent->forceFill(['is_superadmin' => true])->save();
        Tenancy::forget();

        // The agent's own browser: the owner's session above carries the
        // owner's password hash, which `AuthenticateWebSession` would end.
        $this->flushSession();
        $this->actingAs($agent);
        $this->post(route('superadmin.support.store', ['organizationId' => $visited->id]), ['password' => 'password'])
            ->assertRedirect();
        $this->assertSame($visited->id, SupportSession::organizationId());

        $opened = $this->open($url)->assertOk();
        $this->assertStringContainsString('Mensagem compartilhada', $this->slots($opened));
        $this->assertSame($visited->id, SupportSession::organizationId());

        $rows = SuperadminAuditLog::all();
        $this->assertNotEmpty($rows);
        $this->assertStringNotContainsString($token, $rows->toJson());
        $this->assertTrue($rows->contains(fn ($row) => $row->path === 'conversa'));
    }

    // --------------------------------------------------------------- fixtures

    private function customerNamed(string $name): Customer
    {
        Tenancy::useId($this->owner->organization_id);

        return Customer::create([
            'name' => $name,
            'assigned_to' => $this->owner->id,
            'created_by' => $this->owner->id,
        ]);
    }

    private function message(
        User $owner,
        string $content,
        string $direction = 'in',
        $at = null,
        array $metadata = [],
        ?Customer $customer = null,
    ): Interaction {
        Tenancy::useId($this->owner->organization_id);

        return Interaction::create([
            'customer_id' => ($customer ?? $this->customer)->id,
            'user_id' => $owner->id,
            'type' => InteractionType::WhatsApp,
            'content' => $content,
            'occurred_at' => $at ?? now()->subHour(),
            'metadata' => ['direction' => $direction, 'wa_message_id' => 'wamid.'.uniqid(), ...$metadata],
        ]);
    }

    /** What the preview would have carried for these rows, as they are now. */
    private function itemsFor(Interaction ...$rows): array
    {
        return collect($rows)->map(fn (Interaction $row) => [
            'id' => $row->id,
            'hash' => ConversationSharing::fingerprint($row),
        ])->all();
    }

    private function issue(array $items, ?Customer $customer = null): string
    {
        $issued = $this->slots($this->actingAs($this->owner)
            ->postJson(route('customers.shares.store', $customer ?? $this->customer), ['items' => $items])
            ->assertOk());

        preg_match('#https?://[^\s"<]+/conversa/[A-Za-z0-9]{48}#', $issued, $match);
        $this->assertNotEmpty($match, 'The issued link is in the response that created it.');

        return $match[0];
    }

    private function open(string $url): TestResponse
    {
        return $this->postJson(route('shared-conversation.open'), ['token' => $this->tokenOf($url)]);
    }

    private function assertUnavailable(string $url): void
    {
        $this->assertStringContainsString('Este link está indisponível', $this->slots($this->open($url)));
        $this->get($url)->assertOk()->assertSee('Este link está indisponível');
    }

    private function tokenOf(string $url): string
    {
        return substr($url, -48);
    }

    private function period(): array
    {
        return ['from' => now()->subDays(6)->format('Y-m-d'), 'until' => now()->format('Y-m-d')];
    }

    /** The HTML an AJAX answer carries, decoded: the raw JSON escapes every accent. */
    private function slots(TestResponse $response, string $field = 'updatableSlots'): string
    {
        return $field === 'content'
            ? (string) $response->json('content')
            : collect($response->json('updatableSlots'))->pluck('content')->implode("\n");
    }
}
