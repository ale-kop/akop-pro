<?php

namespace Tests\Feature;

use App\Actions\Media\ExtractDocumentText;
use App\Actions\WhatsApp\FetchInteractionMedia;
use App\Actions\WhatsApp\RecordWhatsAppEvent;
use App\Jobs\StoreWhatsAppAttachment;
use App\Jobs\TranscribeWhatsAppAudio;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * A photo or a document a customer sent used to reach the app as the literal
 * string `[imagem]`, and the bytes were gone seven days later — Meta stops
 * resolving a webhook's media id after that, so there was no later.
 *
 * This covers keeping them: webhook → queued job → download → MediaLibrary,
 * and the door back out. Nothing here reads the file. There is no
 * transcription, no description and no model call anywhere in this path — the
 * point is that a salesperson can find the proposal again, not that the app
 * knows what is in it.
 */
class WhatsAppAttachmentTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const MEDIA_ID = 'MEDIA-9999';

    private const SIGNED_URL = 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=MEDIA-9999';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media');
        Http::preventStrayRequests();
    }

    // ------------------------------------------------------------- the webhook

    public function test_it_records_an_image_and_queues_the_store(): void
    {
        Queue::fake();

        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->imagePayload());

        Tenancy::useId($account->organization_id);

        $interaction = Interaction::first();

        $this->assertSame(self::MEDIA_ID, $interaction->metadata['media']['id']);
        $this->assertSame('pending', $interaction->attachmentStatus());

        Queue::assertPushed(
            StoreWhatsAppAttachment::class,
            fn ($job) => $job->organizationId === $account->organization_id
                && $job->interactionId === $interaction->id,
        );
    }

    /**
     * The trap this feature sat one step away from.
     *
     * `queueTranscription()` used to dispatch on the mere presence of a media
     * id, because audio was the only type that had one. Now images do too, and
     * a check for the id alone would send every photo a customer sends to the
     * transcription provider — a paid call, per photo, to read a picture as
     * audio.
     */
    public function test_an_image_is_never_sent_to_the_transcription(): void
    {
        Queue::fake();

        $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->imagePayload());

        Queue::assertNotPushed(TranscribeWhatsAppAudio::class);
    }

    public function test_audio_still_goes_to_the_transcription_and_not_to_the_store(): void
    {
        Queue::fake();

        $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->audioPayload());

        Queue::assertPushed(TranscribeWhatsAppAudio::class);
        Queue::assertNotPushed(StoreWhatsAppAttachment::class);
    }

    /**
     * The file name is the whole point of the feature: it is what somebody
     * types into a search months later, and `[documento]` is not searchable by
     * anything.
     */
    public function test_a_documents_name_becomes_the_content(): void
    {
        Queue::fake();

        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->documentPayload());

        Tenancy::useId($account->organization_id);

        $this->assertSame(
            'Proposta Comercial 2026.pdf — segue a revisada',
            Interaction::first()->content,
        );
    }

    /**
     * A caption is text the person typed. Replacing it with a marker threw away
     * the only words the message had.
     */
    public function test_an_image_caption_becomes_the_content(): void
    {
        Queue::fake();

        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->imagePayload(caption: 'peça que quebrou'));

        Tenancy::useId($account->organization_id);

        $this->assertSame('peça que quebrou', Interaction::first()->content);
    }

    public function test_an_image_with_no_caption_keeps_the_marker(): void
    {
        Queue::fake();

        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->imagePayload());

        Tenancy::useId($account->organization_id);

        $this->assertSame('[imagem]', Interaction::first()->content);
    }

    /**
     * An import is thousands of messages at once, whose media ids are usually
     * already past Meta's seven-day window — downloading them would be a flood
     * of requests for files that are mostly gone.
     */
    public function test_imported_history_records_the_marker_but_downloads_nothing(): void
    {
        Queue::fake();

        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->historyPayload());

        Tenancy::useId($account->organization_id);

        $this->assertSame(self::MEDIA_ID, Interaction::first()->metadata['media']['id']);

        Queue::assertNotPushed(StoreWhatsAppAttachment::class);
    }

    // ----------------------------------------------------------------- the job

    public function test_it_stores_the_file_against_the_interaction(): void
    {
        $this->fakeDownload($this->png(), 'image/png');

        [$organizationId, $interactionId] = $this->recorded($this->imagePayload());

        $this->runJob($organizationId, $interactionId);

        Tenancy::useId($organizationId);

        $interaction = Interaction::find($interactionId);
        $attachment = $interaction->attachment();

        $this->assertNotNull($attachment);
        $this->assertSame('image/png', $attachment->mime_type);
        $this->assertSame('done', $interaction->attachmentStatus());
        $this->assertTrue($interaction->attachmentIsImage());

        // Media is tenant data: a row written with no organization is invisible
        // to everyone, including the person who received the message.
        $this->assertSame($organizationId, $attachment->organization_id);
        Storage::disk('media')->assertExists($attachment->id.'/'.$attachment->file_name);
    }

    public function test_it_keeps_the_documents_own_name(): void
    {
        $this->fakeDownload($this->pdf(), 'application/pdf');

        [$organizationId, $interactionId] = $this->recorded($this->documentPayload());

        $this->runJob($organizationId, $interactionId);

        Tenancy::useId($organizationId);

        $attachment = Interaction::find($interactionId)->attachment();

        $this->assertSame('Proposta Comercial 2026', $attachment->name);
        $this->assertSame('proposta-comercial-2026.pdf', $attachment->file_name);
        $this->assertFalse(Interaction::find($interactionId)->attachmentIsImage());
    }

    /**
     * The sender's phone chose the file name, which makes it hostile input: a
     * `../` in there is a path, not a name.
     */
    public function test_a_hostile_file_name_never_reaches_the_disk(): void
    {
        $this->fakeDownload($this->pdf(), 'application/pdf');

        [$organizationId, $interactionId] = $this->recorded(
            $this->documentPayload(filename: '..\\..\\windows\\system32\\evil.pdf'),
        );

        $this->runJob($organizationId, $interactionId);

        Tenancy::useId($organizationId);

        $fileName = Interaction::find($interactionId)->attachment()->file_name;

        $this->assertStringNotContainsString('..', $fileName);
        $this->assertStringNotContainsString('/', $fileName);
    }

    /**
     * The type is sniffed from the bytes, never read from the webhook: the
     * payload's `mime_type` is whatever the sender's phone claimed.
     *
     * An SVG is a document with script in it. Served from our own origin — the
     * only way out is `media.show`, on the app's domain — storing one would be
     * XSS with our name on it. Same reasoning as the avatar upload rule in
     * CLAUDE.md, one step stricter because this file came from a stranger.
     */
    public function test_a_type_we_refuse_is_never_stored_however_it_is_labelled(): void
    {
        $this->fakeDownload('<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>', 'image/png');

        [$organizationId, $interactionId] = $this->recorded($this->imagePayload());

        $this->runJob($organizationId, $interactionId);

        Tenancy::useId($organizationId);

        $interaction = Interaction::find($interactionId);

        $this->assertNull($interaction->attachment());
        $this->assertSame('rejected', $interaction->attachmentStatus());
    }

    public function test_it_leaves_no_tenant_behind(): void
    {
        $this->fakeDownload($this->png(), 'image/png');

        [$organizationId, $interactionId] = $this->recorded($this->imagePayload());

        $this->runJob($organizationId, $interactionId);

        $this->assertNull(Tenancy::current());
    }

    /**
     * The salesperson was shown a message with a file on it. Leaving the status
     * on `processing` forever is the timeline lying about work that stopped.
     */
    public function test_a_failed_job_says_so_on_the_interaction(): void
    {
        [$organizationId, $interactionId] = $this->recorded($this->imagePayload());

        Tenancy::forget();

        (new StoreWhatsAppAttachment($organizationId, $interactionId))
            ->failed(new \RuntimeException('a CDN caiu'));

        Tenancy::useId($organizationId);

        $this->assertSame('failed', Interaction::find($interactionId)->attachmentStatus());
    }

    /**
     * The document is read into plain text so it can be found by what is inside
     * it, not only by its name. A parser, not a model — the same one the CV
     * upload has used since it shipped.
     */
    public function test_a_documents_text_is_extracted_for_searching(): void
    {
        $this->fakeDownload(file_get_contents(base_path('tests/Fixtures/sample.pdf')), 'application/pdf');

        [$organizationId, $interactionId] = $this->recorded($this->documentPayload());

        $this->runJob($organizationId, $interactionId);

        Tenancy::useId($organizationId);

        $text = Interaction::find($interactionId)->attachment()->getCustomProperty('extracted_text');

        $this->assertNotSame('', trim((string) $text));
    }

    /**
     * `ExtractDocumentText` falls back to `file_get_contents()` for anything it
     * does not recognise, which for a photo means writing the raw bytes into
     * `custom_properties` as mangled UTF-8 — megabytes of noise in a column
     * loaded on every read of that media.
     */
    public function test_an_image_is_never_run_through_the_text_extraction(): void
    {
        $this->fakeDownload($this->png(), 'image/png');

        [$organizationId, $interactionId] = $this->recorded($this->imagePayload());

        $this->runJob($organizationId, $interactionId);

        Tenancy::useId($organizationId);

        $this->assertNull(
            Interaction::find($interactionId)->attachment()->getCustomProperty('extracted_text'),
        );
    }

    // --------------------------------------------------------------- serving

    /**
     * A photo is rendered in the timeline, so it has to come back inline. A
     * document must not: an inline response is what turns "we kept your
     * customer's file" into script running on the app's own origin.
     */
    public function test_an_image_is_served_inline(): void
    {
        $response = $this->fetchStored($this->imagePayload(), $this->png(), 'image/png');

        $this->assertStringNotContainsString('attachment', (string) $response->headers->get('content-disposition'));
        $this->assertSame('nosniff', $response->headers->get('x-content-type-options'));
    }

    public function test_a_document_is_never_served_inline(): void
    {
        $response = $this->fetchStored($this->documentPayload(), $this->pdf(), 'application/pdf');

        $this->assertStringContainsString('attachment', (string) $response->headers->get('content-disposition'));
        $this->assertSame('nosniff', $response->headers->get('x-content-type-options'));
    }

    /**
     * The disk is private and this route is the only door — so the door is
     * where another organization has to be stopped.
     */
    public function test_another_organizations_attachment_is_not_served(): void
    {
        $this->fakeDownload($this->png(), 'image/png');

        [$organizationId, $interactionId] = $this->recorded($this->imagePayload());

        $this->runJob($organizationId, $interactionId);

        Tenancy::useId($organizationId);
        $attachment = Interaction::find($interactionId)->attachment();
        Tenancy::forget();

        $stranger = User::factory()->create([
            'organization_id' => Organization::factory()->create(['slug' => 'outra']),
        ]);

        $this->actingAs($stranger)
            ->get(route('media.show', ['media' => $attachment->id]))
            ->assertNotFound();
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Webhook → job → the file requested over HTTP, as its owner.
     *
     * One download per test on purpose: `Http::fake()` *merges* stubs and the
     * first registered match wins, so faking a second download inside the same
     * test is silently ignored — the second file comes back as the first one's
     * bytes, and an assertion about the document's content type ends up made
     * against a PNG.
     */
    private function fetchStored(array $payload, string $bytes, string $mimeType)
    {
        $this->fakeDownload($bytes, $mimeType);

        [$organizationId, $interactionId] = $this->recorded($payload);

        $this->runJob($organizationId, $interactionId);

        Tenancy::useId($organizationId);

        $owner = User::firstWhere('organization_id', $organizationId);
        $attachment = Interaction::find($interactionId)->attachment();

        return $this->actingAs($owner)
            ->get(route('media.show', ['media' => $attachment]))
            ->assertOk();
    }

    /**
     * Runs the webhook and returns what the job will need.
     *
     * @return array{0: int, 1: int}
     */
    private function recorded(array $payload): array
    {
        Queue::fake();

        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($payload);

        Tenancy::useId($account->organization_id);

        $interactionId = Interaction::latest('id')->first()->id;

        Tenancy::forget();

        return [$account->organization_id, $interactionId];
    }

    private function runJob(int $organizationId, int $interactionId): void
    {
        Tenancy::forget();

        (new StoreWhatsAppAttachment($organizationId, $interactionId))
            ->handle(app(FetchInteractionMedia::class), app(ExtractDocumentText::class));
    }

    private function fakeDownload(string $bytes, string $mimeType): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'url' => self::SIGNED_URL,
                'mime_type' => $mimeType,
                'file_size' => strlen($bytes),
            ]),
            'lookaside.fbsbx.com/*' => Http::response($bytes),
        ]);
    }

    /**
     * A real 1×1 PNG: the type is sniffed from the bytes, so a placeholder
     * string would be rejected for the right reason and prove nothing.
     */
    private function png(): string
    {
        return base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        );
    }

    private function pdf(): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    }

    private function account(): WhatsappAccount
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(['slug' => 'akop']),
        ]);

        $account = WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $user->organization_id,
            'user_id' => $user->id,
            'waba_id' => '1111',
            'access_token' => 'token-do-cliente',
        ]);

        WhatsappNumber::withoutGlobalScopes()->create([
            'organization_id' => $account->organization_id,
            'whatsapp_account_id' => $account->id,
            'user_id' => $user->id,
            'phone_number_id' => '2222',
            'display_phone_number' => '5520900002222',
        ]);

        return $account;
    }

    private function imagePayload(?string $caption = null): array
    {
        return $this->payload([
            'id' => 'wamid.IMG.'.uniqid(),
            'from' => '5520988880001',
            'timestamp' => '1750000000',
            'type' => 'image',
            'image' => array_filter([
                'id' => self::MEDIA_ID,
                'mime_type' => 'image/jpeg',
                'caption' => $caption,
            ]),
        ]);
    }

    private function documentPayload(string $filename = 'Proposta Comercial 2026.pdf'): array
    {
        return $this->payload([
            'id' => 'wamid.DOC.'.uniqid(),
            'from' => '5520988880001',
            'timestamp' => '1750000000',
            'type' => 'document',
            'document' => [
                'id' => self::MEDIA_ID,
                'mime_type' => 'application/pdf',
                'filename' => $filename,
                'caption' => 'segue a revisada',
            ],
        ]);
    }

    private function audioPayload(): array
    {
        return $this->payload([
            'id' => 'wamid.AUDIO',
            'from' => '5520988880001',
            'timestamp' => '1750000000',
            'type' => 'audio',
            'audio' => ['id' => self::MEDIA_ID, 'mime_type' => 'audio/ogg', 'voice' => true],
        ]);
    }

    private function payload(array $message): array
    {
        return [
            'entry' => [[
                'id' => '1111',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => [
                            'display_phone_number' => '5520900002222',
                            'phone_number_id' => '2222',
                        ],
                        'contacts' => [[
                            'wa_id' => '5520988880001',
                            'profile' => ['name' => 'Maria Souza'],
                        ]],
                        'messages' => [$message],
                    ],
                ]],
            ]],
        ];
    }

    private function historyPayload(): array
    {
        return [
            'entry' => [[
                'id' => '1111',
                'changes' => [[
                    'field' => 'history',
                    'value' => [
                        'metadata' => [
                            'display_phone_number' => '5520900002222',
                            'phone_number_id' => '2222',
                        ],
                        'history' => [[
                            'metadata' => ['phase' => 0, 'chunk_order' => 1, 'progress' => 100],
                            'threads' => [[
                                'id' => '5520988880001',
                                'messages' => [[
                                    'id' => 'wamid.HIST.IMG',
                                    'from' => '5520988880001',
                                    'timestamp' => '1750000000',
                                    'type' => 'image',
                                    'image' => ['id' => self::MEDIA_ID, 'mime_type' => 'image/jpeg'],
                                    'history_context' => ['status' => 'DELIVERED'],
                                ]],
                            ]],
                        ]],
                    ],
                ]],
            ]],
        ];
    }
}
