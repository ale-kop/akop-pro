<?php

namespace Tests\Feature;

use App\Actions\Agenda\RecordPendingRequests;
use App\Actions\LinkedDevice\ApplyLinkedDeviceChange;
use App\Actions\LinkedDevice\RecordLinkedDeviceMessages;
use App\Actions\Organizations\RemoveMember;
use App\Actions\WhatsApp\RecordWhatsAppEvent;
use App\Actions\WhatsApp\SendWhatsAppMessage;
use App\Ai\TunedAgent;
use App\Enums\CustomerKind;
use App\Enums\InteractionType;
use App\Enums\UserRole;
use App\Jobs\AnalyzeConversationHistory;
use App\Jobs\DetectPendingRequests;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Interaction;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappLinkedDevice;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Prompts\AgentPrompt;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * A conversation between two colleagues is recorded as the owner's colleague
 * thread, never as a customer, and only tasks and destaques come out of it
 * (README, "Colleague conversations"). This class holds the
 * writing and the deriving; `ColleagueThreadPrivacyTest` holds who sees it.
 */
class ColleagueConversationsTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const ANA = '5520900000001';

    private const PEDRO = '5520987650002';

    private const ASSISTANT = '5520999999999';

    private User $ana;

    private User $pedro;

    private WhatsappLinkedDevice $device;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Storage::fake('media');
        config(['services.whatsapp.assistant.number' => self::ASSISTANT]);

        $this->ana = User::factory()->create(['name' => 'Ana Souza', 'whatsapp_number' => self::ANA, 'whatsapp_verified_at' => now()]);
        Tenancy::useId($this->ana->organization_id);
        $this->pedro = $this->teammate(self::PEDRO, 'Pedro Lima');
        $this->device = WhatsappLinkedDevice::create(['user_id' => $this->ana->id, 'phone' => self::ANA, 'status' => 'connected']);
    }

    // ------------------------------------------------------------ the direct connection

    public function test_a_colleague_becomes_the_owners_thread_under_their_own_name(): void
    {
        $this->assertSame(['created'], $this->record($this->row(['pushName' => 'Pedroca 🚀'])));

        $this->assertSame(0, Customer::count());
        $thread = Customer::threadsOf($this->ana)->sole();
        $this->assertSame(CustomerKind::Colleague, $thread->kind);
        $this->assertSame($this->pedro->id, $thread->colleague_user_id);
        $this->assertSame($this->ana->id, $thread->assigned_to);
        // The colleague's name in the team, not what their phone announces.
        $this->assertSame('Pedro Lima', $thread->name);
        $this->assertSame($thread->id, Interaction::sole()->customer_id);
    }

    public function test_the_other_spelling_of_a_colleague_lands_in_the_same_thread(): void
    {
        $this->record($this->row());
        // The same line without the mobile ninth digit.
        $this->record($this->row(['number' => '552087650002']));

        $this->assertSame(1, Customer::threadsOf($this->ana)->count());
        $this->assertSame(2, Interaction::count());
    }

    public function test_the_owners_own_number_the_assistant_and_an_organization_number_stay_out(): void
    {
        $account = WhatsappAccount::create(['user_id' => $this->ana->id, 'waba_id' => 'WABA-1', 'access_token' => 't']);
        WhatsappNumber::create(['whatsapp_account_id' => $account->id, 'phone_number_id' => 'P-1', 'display_phone_number' => '+55 20 3000-0000']);

        $this->assertSame(
            ['skipped:reserved:seller_handset', 'canary', 'skipped:reserved:organization_number'],
            $this->record(
                $this->row(['number' => self::ANA, 'fromMe' => true]),
                $this->row(['number' => self::ASSISTANT]),
                $this->row(['number' => '552030000000']),
            ),
        );
        $this->assertSame(0, Customer::withoutGlobalScope(Customer::THREADS_SCOPE)->count());
    }

    /**
     * Somebody who left the team is no longer a `users` row in scope. Their
     * conversation keeps landing in the thread instead of turning into a
     * customer behind the owner's back.
     */
    public function test_a_colleague_who_left_keeps_landing_in_the_thread(): void
    {
        $this->record($this->row());
        $this->pedro->delete();

        $this->assertSame(['created'], $this->record($this->row(['text' => 'ainda tá aí?'])));

        $this->assertSame(0, Customer::count());
        $this->assertSame(2, Customer::threadsOf($this->ana)->sole()->interactions()->count());
    }

    /**
     * Under Coexistence a seller's business line is their login handset, so a
     * colleague's number is a teammate's handset *and* one of the
     * organization's lines. Teammate wins — that order in
     * `ReservedNumbers::matching()` is what keeps every Coexistence colleague
     * from being dropped as "an organization number".
     */
    public function test_a_colleague_whose_handset_is_their_business_line_is_still_a_thread(): void
    {
        $this->businessLineOf($this->pedro);

        $this->assertSame(['created'], $this->record($this->row()));
        $this->assertSame($this->pedro->id, Customer::threadsOf($this->ana)->sole()->colleague_user_id);
    }

    /**
     * `RemoveMember` releases the person and leaves the line: their handset
     * is still one of the organization's numbers, and the thread is found
     * before that rule refuses it.
     */
    public function test_a_coexistence_colleague_who_left_keeps_landing_in_the_thread(): void
    {
        $this->businessLineOf($this->pedro);
        $this->record($this->row());

        app(RemoveMember::class)->handle($this->pedro->refresh());

        $this->assertSame(['created'], $this->record($this->row(['text' => 'ainda tá aí?'])));
        $this->assertSame(2, Customer::threadsOf($this->ana)->sole()->interactions()->count());
    }

    /** The thread follows the person while the number is a teammate's. */
    public function test_a_colleague_on_a_new_phone_stays_one_conversation(): void
    {
        $this->record($this->row());
        $this->pedro->forceFill(['whatsapp_number' => '5520987650099'])->save();

        $this->record($this->row(['id' => 'NEW1', 'number' => '5520987650099', 'text' => 'troquei de celular']));
        // The old phone is nobody's now, and still the same conversation.
        $this->record($this->row(['text' => 'esse é o antigo']));

        $this->assertSame(1, Customer::threadsOf($this->ana)->count());
        $this->assertSame(3, Interaction::count());
        // A delete from the new phone finds the conversation too.
        $this->assertSame(['revoked'], $this->record($this->row(['number' => '5520987650099', 'kind' => 'revoke', 'target' => 'NEW1', 'text' => ''])));
    }

    /**
     * A corporate phone handed on to the next salesperson: the number is
     * someone else's now, and so is the conversation. The one with the person
     * who left is a customer by then (`ConvertColleagueThreads`) and keeps its
     * history; the next salesperson gets a thread of their own.
     */
    public function test_a_handset_handed_on_to_the_next_salesperson_starts_their_own_conversation(): void
    {
        $this->record($this->row());
        $old = Customer::threadsOf($this->ana)->sole();
        app(RemoveMember::class)->handle($this->pedro->refresh());
        $diego = $this->teammate(self::PEDRO, 'Diego Alves');

        $this->assertSame(['created'], $this->record($this->row(['text' => 'oi, sou o Diego'])));

        $new = Customer::threadsOf($this->ana)->where('colleague_user_id', $diego->id)->sole();
        $this->assertSame('Diego Alves', $new->name);
        $this->assertSame(1, $new->interactions()->count());
        $this->assertSame(1, $old->interactions()->count());
        $this->assertSame(CustomerKind::Customer, $old->refresh()->kind);
    }

    public function test_a_delete_inside_a_thread_is_applied(): void
    {
        $this->record($this->row(['id' => 'M1', 'text' => 'senha do wifi: 1234']));

        $this->assertSame(['revoked'], $this->record($this->row(['kind' => 'revoke', 'target' => 'M1', 'text' => ''])));
        $this->assertSame(ApplyLinkedDeviceChange::REVOKED_TEXT, Interaction::sole()->content);
    }

    /** The conversation insight has one reader, the recommendation, and a thread has none. */
    public function test_a_thread_never_queues_the_conversation_insight(): void
    {
        $this->record(...array_map(fn (int $n) => $this->row(['text' => "mensagem {$n}"]), range(1, 6)));

        Queue::assertNotPushed(AnalyzeConversationHistory::class);
    }

    // ------------------------------------------------------------- webhook

    public function test_the_webhook_files_a_colleague_under_the_numbers_owner(): void
    {
        $this->businessLine(owner: $this->ana);

        app(RecordWhatsAppEvent::class)->handle($this->webhook(from: self::PEDRO));

        Tenancy::useId($this->ana->organization_id);
        $thread = Customer::threadsOf($this->ana)->sole();
        $this->assertSame($this->pedro->id, $thread->colleague_user_id);
        $this->assertSame($thread->id, Interaction::sole()->customer_id);
        $this->assertSame(0, Customer::count());
    }

    /**
     * The redelivery guard reads `interactions` by `wa_message_id`. A scope on
     * the messages would have hidden the thread's row from it, and every Meta
     * redelivery would have written the message again.
     */
    public function test_a_redelivered_colleague_message_stays_one_row(): void
    {
        $this->businessLine(owner: $this->ana);

        app(RecordWhatsAppEvent::class)->handle($this->webhook(from: self::PEDRO));
        app(RecordWhatsAppEvent::class)->handle($this->webhook(from: self::PEDRO));

        Tenancy::useId($this->ana->organization_id);
        $this->assertSame(1, Interaction::count());
    }

    /**
     * With no owner on the number or the account, the webhook falls back to
     * the organization's oldest user for a customer. A thread filed under
     * somebody who is not in the conversation is the leak decision 1 forbids.
     */
    public function test_the_webhooks_fallback_owner_writes_no_thread(): void
    {
        $this->businessLine(owner: null);

        app(RecordWhatsAppEvent::class)->handle($this->webhook(from: self::PEDRO));

        Tenancy::useId($this->ana->organization_id);
        $this->assertSame(0, Customer::withoutGlobalScope(Customer::THREADS_SCOPE)->count());
        $this->assertSame(0, Interaction::count());
    }

    // ------------------------------------------------------- our own sender

    public function test_a_send_to_a_colleague_lands_in_the_thread_their_replies_land_in(): void
    {
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.SENT']]])]);
        $this->actingAs($this->ana);
        $this->record($this->row());

        app(SendWhatsAppMessage::class)->from($this->businessLine(owner: $this->ana), self::PEDRO, 'Mandei a planilha');

        $this->assertSame(1, Customer::threadsOf($this->ana)->count());
        $this->assertSame(0, Customer::count());
        $this->assertSame(Customer::threadsOf($this->ana)->sole()->id, Interaction::firstWhere('metadata->wa_message_id', 'wamid.SENT')->customer_id);
    }

    // ------------------------------------------------------------- indexes

    public function test_a_colleague_is_a_thread_under_every_teammate_and_never_a_second_customer(): void
    {
        $carla = $this->teammate('5520900000003', 'Carla Dias');

        foreach ([$this->ana, $carla] as $owner) {
            Customer::withoutGlobalScope(Customer::THREADS_SCOPE)->create([
                'kind' => CustomerKind::Colleague, 'assigned_to' => $owner->id, 'colleague_user_id' => $this->pedro->id,
                'name' => 'Pedro Lima', 'whatsapp_number' => self::PEDRO,
            ]);
        }
        Customer::create(['name' => 'Pedro como cliente', 'whatsapp_number' => self::PEDRO]);

        $this->expectException(UniqueConstraintViolationException::class);
        DB::transaction(fn () => Customer::create(['name' => 'Pedro de novo', 'whatsapp_number' => self::PEDRO]));
    }

    // ------------------------------------------------------------ deriving

    public function test_a_thread_is_read_for_tasks_and_never_for_a_negocio(): void
    {
        $thread = $this->thread();
        $message = $thread->interactions()->create([
            'user_id' => $this->ana->id, 'type' => InteractionType::WhatsApp, 'occurred_at' => now()->subHours(2),
            'content' => 'me manda a planilha do Grupo X', 'metadata' => ['direction' => 'in', 'type' => 'text'],
        ]);

        $this->assertContains($thread->id, RecordPendingRequests::candidates()->pluck('id')->all());

        TunedAgent::fake([json_encode([
            'pending' => [[
                'reason' => 'cliente_pediu', 'title' => 'Enviar a planilha do Grupo X', 'description' => 'Pedro pediu a planilha.',
                'quote' => 'me manda a planilha do Grupo X', 'message' => 1, 'deadline' => null, 'duplicate_of' => null,
            ]],
            'promises' => [],
            // What a model may still answer: written nowhere.
            'deal' => ['title' => 'Planilha', 'value' => 5000, 'value_message' => 1, 'quote' => 'me manda a planilha do Grupo X'],
        ])]);

        Tenancy::forget();
        (new DetectPendingRequests($this->ana->organization_id, $thread->id))->handle(app(RecordPendingRequests::class));
        Tenancy::useId($this->ana->organization_id);

        $this->assertSame('Enviar a planilha do Grupo X', AgendaEntry::sole()->title);
        $this->assertSame($thread->id, AgendaEntry::sole()->customer_id);
        $this->assertSame($message->id, AgendaEntry::sole()->interaction_id);
        $this->assertSame(0, Deal::count());
        TunedAgent::assertPrompted(fn (AgentPrompt $prompt) => str_contains($prompt->agent->instructions(), 'between two colleagues')
            && ! str_contains($prompt->agent->instructions(), '## What is being negotiated')
            && $prompt->contains('Colega: Pedro Lima'));
    }

    // ------------------------------------------------------- owner removal

    public function test_removing_the_owner_deletes_their_threads_for_good_and_leaves_the_others(): void
    {
        User::factory()->create(['organization_id' => $this->ana->organization_id, 'role' => UserRole::Admin]);
        $this->record($this->row(['kind' => 'image', 'text' => '[imagem]']));
        $owned = Customer::threadsOf($this->ana)->sole();
        $file = $this->attach($owned->interactions()->sole());
        $owned->agendaEntries()->create(['kind' => 'task', 'title' => 'Mandar a planilha', 'source' => 'manual']);

        // Pedro's own side of the conversation, where Ana is the colleague.
        $theirs = Customer::withoutGlobalScope(Customer::THREADS_SCOPE)->create([
            'kind' => CustomerKind::Colleague, 'assigned_to' => $this->pedro->id, 'colleague_user_id' => $this->ana->id,
            'name' => 'Ana Souza', 'whatsapp_number' => self::ANA,
        ]);

        app(RemoveMember::class)->handle($this->ana);

        $this->assertNull(Customer::withoutGlobalScope(Customer::THREADS_SCOPE)->withTrashed()->find($owned->id));
        $this->assertSame(0, Interaction::withTrashed()->count());
        $this->assertSame(0, AgendaEntry::withTrashed()->count());
        Storage::disk('media')->assertMissing($file->getPathRelativeToRoot());
        $this->assertModelExists($theirs);
    }

    // -------------------------------------------------------------- rename

    public function test_a_colleagues_rename_reaches_every_thread_named_after_them(): void
    {
        $thread = $this->thread();

        // With no tenant entered: a rename can come from a path with no request.
        Tenancy::forget();
        $this->pedro->update(['name' => 'Pedro Lima Neto']);
        Tenancy::useId($this->ana->organization_id);

        $this->assertSame('Pedro Lima Neto', $thread->refresh()->name);
    }

    // ------------------------------------------------------------- helpers

    private function teammate(string $number, string $name): User
    {
        return User::factory()->create([
            'organization_id' => $this->ana->organization_id,
            'name' => $name,
            'whatsapp_number' => $number,
            'whatsapp_verified_at' => now(),
        ]);
    }

    private function thread(): Customer
    {
        return Customer::withoutGlobalScope(Customer::THREADS_SCOPE)->create([
            'kind' => CustomerKind::Colleague, 'assigned_to' => $this->ana->id, 'created_by' => $this->ana->id,
            'colleague_user_id' => $this->pedro->id, 'name' => 'Pedro Lima', 'whatsapp_number' => self::PEDRO,
        ]);
    }

    private function row(array $overrides = []): array
    {
        static $seq = 900;

        return [
            'seq' => ++$seq,
            'id' => '3EB0'.strtoupper(bin2hex(random_bytes(6))),
            'number' => self::PEDRO,
            'lid' => null,
            'fromMe' => false,
            'at' => now()->getTimestampMs(),
            'kind' => 'text',
            'text' => 'me manda a planilha do Grupo X até sexta',
            'via' => 'live',
            'pushName' => null,
            'receivedBy' => self::ANA,
            'receivedAt' => now()->getTimestampMs(),
            ...$overrides,
        ];
    }

    private function record(array ...$rows): array
    {
        return array_column(app(RecordLinkedDeviceMessages::class)->handle($this->device->refresh(), $rows), 'state');
    }

    private function attach(Interaction $interaction)
    {
        $path = tempnam(sys_get_temp_dir(), 'thread-');
        file_put_contents($path, 'bytes');

        return $interaction->addMedia($path)->toMediaCollection(Interaction::ATTACHMENTS);
    }

    /** Coexistence: the colleague's login handset is their business line. */
    private function businessLineOf(User $colleague): void
    {
        $account = WhatsappAccount::create(['user_id' => $colleague->id, 'waba_id' => 'WABA-'.$colleague->id, 'access_token' => 't']);
        WhatsappNumber::create([
            'whatsapp_account_id' => $account->id,
            'user_id' => $colleague->id,
            'phone_number_id' => 'LINE-'.$colleague->id,
            'display_phone_number' => '+55 20 98765-0002',
        ]);
    }

    private function businessLine(?User $owner): WhatsappNumber
    {
        $account = WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $this->ana->organization_id,
            'user_id' => $owner?->id,
            'waba_id' => '1111',
            'access_token' => 'token-do-cliente',
        ]);

        return WhatsappNumber::withoutGlobalScopes()->create([
            'organization_id' => $this->ana->organization_id,
            'whatsapp_account_id' => $account->id,
            'user_id' => $owner?->id,
            'phone_number_id' => '2222',
            'display_phone_number' => '+55 20 90000-2222',
        ]);
    }

    private function webhook(string $from): array
    {
        return ['entry' => [[
            'id' => '1111',
            'changes' => [[
                'field' => 'messages',
                'value' => [
                    'metadata' => ['display_phone_number' => '+55 20 90000-2222', 'phone_number_id' => '2222'],
                    'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Pedroca']]],
                    'messages' => [[
                        'id' => 'wamid.COLLEAGUE',
                        'from' => $from,
                        'timestamp' => (string) now()->timestamp,
                        'type' => 'text',
                        'text' => ['body' => 'me manda a planilha'],
                    ]],
                ],
            ]],
        ]]];
    }
}
