<?php

namespace Tests\Feature;

use App\Actions\Media\TranscribeAudio;
use App\Actions\WhatsApp\FetchInteractionMedia;
use App\Actions\WhatsApp\RecordWhatsAppEvent;
use App\Jobs\TranscribeWhatsAppAudio;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Transcription;
use RuntimeException;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * A voice note reaches the app as the literal string `[áudio]`, and left that
 * way it is what the conversation insight, the scan and the recommendation
 * read — all three blind to the messages carrying the most tone. This covers
 * the path that replaces it with words: webhook → queued
 * job → download → transcript back into `Interaction::content`.
 */
class WhatsAppAudioTranscriptionTest extends TestCase
{
    use RefreshesTenantDatabase;

    private const MEDIA_ID = 'MEDIA-1234';

    private const SIGNED_URL = 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=MEDIA-1234';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.transcription', [
            'provider' => 'openai',
            'model' => 'gpt-4o-transcribe',
            'language' => 'pt',
        ]);

        Http::preventStrayRequests();
    }

    public function test_the_webhook_records_the_media_reference_and_queues_the_transcription(): void
    {
        Queue::fake();

        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->audioPayload());

        Tenancy::useId($account->organization_id);

        $interaction = Interaction::first();

        // The marker is what the timeline shows until the worker gets there —
        // never an empty message.
        $this->assertSame('[áudio]', $interaction->content);
        $this->assertSame(self::MEDIA_ID, $interaction->metadata['media']['id']);
        $this->assertSame('audio/ogg; codecs=opus', $interaction->metadata['media']['mime']);
        $this->assertTrue($interaction->metadata['media']['voice']);
        $this->assertSame('pending', $interaction->transcriptionStatus());

        Queue::assertPushed(
            TranscribeWhatsAppAudio::class,
            fn ($job) => $job->organizationId === $account->organization_id
                && $job->interactionId === $interaction->id,
        );
    }

    public function test_a_text_message_queues_no_transcription(): void
    {
        Queue::fake();

        $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->textPayload());

        Queue::assertNotPushed(TranscribeWhatsAppAudio::class);
    }

    /**
     * The whole point of the feature: the transcript lands in `content`, the
     * one column every AI analysis in the app builds its prompt from.
     */
    public function test_it_writes_the_transcript_into_the_content_the_analyses_read(): void
    {
        $this->fakeMediaDownload();
        Transcription::fake(['Bom dia, ainda tem o modelo azul disponível?']);

        [$organizationId, $interactionId] = $this->recordedAudio();

        $this->runJob($organizationId, $interactionId);

        Tenancy::useId($organizationId);

        $interaction = Interaction::find($interactionId);

        $this->assertSame('Bom dia, ainda tem o modelo azul disponível?', $interaction->content);
        $this->assertSame('done', $interaction->transcriptionStatus());
        $this->assertSame('openai/gpt-4o-transcribe', $interaction->metadata['transcription']['model']);

        // The media reference survives the update — losing it while merging the
        // metadata would leave no record of what the message originally was.
        $this->assertSame(self::MEDIA_ID, $interaction->metadata['media']['id']);
    }

    /**
     * `laravel/ai` picks the filename it uploads from the mime type, comparing the
     * string exactly — so `audio/ogg; codecs=opus`, which is what every
     * WhatsApp voice note carries, misses the Ogg arm and gets sent named
     * `audio.mp3`. Nothing errors; the transcription just comes back wrong or
     * refused.
     */
    public function test_it_strips_the_codec_parameter_before_handing_the_audio_over(): void
    {
        $this->fakeMediaDownload();
        Transcription::fake(['Tudo certo.']);

        [$organizationId, $interactionId] = $this->recordedAudio();

        $this->runJob($organizationId, $interactionId);

        Transcription::assertGenerated(
            fn ($prompt) => $prompt->audio->mimeType() === 'audio/ogg'
                // Told the language, the model stops guessing between pt and es
                // on short, noisy recordings.
                && $prompt->language === 'pt'
                && $prompt->model === 'gpt-4o-transcribe',
        );
    }

    public function test_it_asks_for_the_whole_recording_not_the_part_before_the_first_pause(): void
    {
        $this->fakeMediaDownload();
        Transcription::fake(['Tudo certo.']);

        [$organizationId, $interactionId] = $this->recordedAudio();

        $this->runJob($organizationId, $interactionId);

        Transcription::assertGenerated(fn ($prompt) => $prompt->providerOptions === ['chunking_strategy' => 'auto']);
    }

    public function test_a_model_that_does_not_take_chunking_is_not_sent_it(): void
    {
        config(['services.transcription.model' => 'whisper-1']);
        $this->fakeMediaDownload();
        Transcription::fake(['Tudo certo.']);

        [$organizationId, $interactionId] = $this->recordedAudio();

        $this->runJob($organizationId, $interactionId);

        Transcription::assertGenerated(fn ($prompt) => $prompt->model === 'whisper-1' && $prompt->providerOptions === []);
    }

    /**
     * `QUEUE_CONNECTION=sync` would run this inside the request that dispatched
     * it, where a tenant is already set — and the job would pass here while
     * being broken on a real worker. Clearing the tenant first is what makes
     * the test exercise `Tenancy::useId()`: without it, `interactions` is under
     * RLS, the `find()` comes back null, and the job returns reporting success.
     */
    public function test_it_enters_the_tenant_before_touching_the_interaction(): void
    {
        $this->fakeMediaDownload();
        Transcription::fake(['Consigo passar amanhã.']);

        [$organizationId, $interactionId] = $this->recordedAudio();

        Tenancy::forget();

        $this->runJob($organizationId, $interactionId);

        Tenancy::useId($organizationId);

        $this->assertSame('Consigo passar amanhã.', Interaction::find($interactionId)->content);
    }

    /**
     * Silence, background noise, a misfired recording. Overwriting the marker
     * with an empty string would leave a blank line in the timeline and an
     * empty turn in every prompt built from the history.
     */
    public function test_it_keeps_the_marker_when_the_audio_carries_no_speech(): void
    {
        $this->fakeMediaDownload();
        Transcription::fake(['   ']);

        [$organizationId, $interactionId] = $this->recordedAudio();

        $this->runJob($organizationId, $interactionId);

        Tenancy::useId($organizationId);

        $interaction = Interaction::find($interactionId);

        $this->assertSame('[áudio]', $interaction->content);
        $this->assertSame('empty', $interaction->transcriptionStatus());
    }

    /**
     * Meta stops resolving a webhook's media id after seven days, and answers
     * with a 200 carrying no url. Failing loudly is the point: the alternative
     * is a job that reports success and leaves the interaction on `processing`
     * for good.
     */
    public function test_it_fails_when_meta_no_longer_resolves_the_media_id(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response([]),
        ]);

        [$organizationId, $interactionId] = $this->recordedAudio();

        $this->expectException(RuntimeException::class);

        try {
            $this->runJob($organizationId, $interactionId);
        } finally {
            Tenancy::useId($organizationId);

            $this->assertSame('processing', Interaction::find($interactionId)->transcriptionStatus());
        }
    }

    /**
     * Marking the attempt as failed is an UPDATE, and RLS filters it exactly
     * like everything else — with no tenant it matches zero rows and reports
     * success, leaving the interaction stuck on `processing`.
     */
    public function test_the_failed_hook_marks_the_interaction_under_its_own_tenant(): void
    {
        [$organizationId, $interactionId] = $this->recordedAudio();

        Tenancy::forget();

        (new TranscribeWhatsAppAudio($organizationId, $interactionId))
            ->failed(new RuntimeException('provider down'));

        Tenancy::useId($organizationId);

        $this->assertSame('failed', Interaction::find($interactionId)->transcriptionStatus());
    }

    /**
     * The number was unassigned, or the WABA disconnected, between the webhook
     * and the worker. Nothing to fetch and nothing to fetch it with — not a
     * failure worth retrying three times.
     */
    public function test_it_skips_quietly_when_the_token_is_gone(): void
    {
        [$organizationId, $interactionId] = $this->recordedAudio();

        Tenancy::useId($organizationId);
        WhatsappNumber::query()->delete();
        Tenancy::forget();

        $this->runJob($organizationId, $interactionId);

        Tenancy::useId($organizationId);

        $interaction = Interaction::find($interactionId);

        $this->assertSame('skipped', $interaction->transcriptionStatus());
        $this->assertSame('[áudio]', $interaction->content);
    }

    /**
     * Records an inbound voice note through the real webhook path and returns
     * the organization and interaction the job will be given.
     *
     * @return array{0: int, 1: int}
     */
    private function recordedAudio(): array
    {
        Queue::fake();

        $account = $this->account();

        app(RecordWhatsAppEvent::class)->handle($this->audioPayload());

        Tenancy::useId($account->organization_id);

        $interactionId = Interaction::first()->id;

        Tenancy::forget();

        return [$account->organization_id, $interactionId];
    }

    private function runJob(int $organizationId, int $interactionId): void
    {
        (new TranscribeWhatsAppAudio($organizationId, $interactionId))->handle(
            app(FetchInteractionMedia::class),
            app(TranscribeAudio::class),
        );
    }

    /**
     * The two hops the Cloud API forces: resolve the id on Graph, then fetch
     * the bytes from a different host entirely.
     */
    private function fakeMediaDownload(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'url' => self::SIGNED_URL,
                'mime_type' => 'audio/ogg; codecs=opus',
                'file_size' => 12345,
            ]),
            'lookaside.fbsbx.com/*' => Http::response('OggS-fake-bytes'),
        ]);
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
            'display_phone_number' => '+55 20 90000-2222',
        ]);

        return $account;
    }

    private function audioPayload(): array
    {
        return $this->payload([
            'id' => 'wamid.AUDIO',
            'from' => '5520988880001',
            'timestamp' => '1750000000',
            'type' => 'audio',
            'audio' => [
                'id' => self::MEDIA_ID,
                'mime_type' => 'audio/ogg; codecs=opus',
                'sha256' => 'abc123',
                'voice' => true,
            ],
        ]);
    }

    private function textPayload(): array
    {
        return $this->payload([
            'id' => 'wamid.TEXT',
            'from' => '5520988880001',
            'timestamp' => '1750000000',
            'type' => 'text',
            'text' => ['body' => 'Oi, quero saber do plano'],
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
                        'metadata' => ['phone_number_id' => '2222'],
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
}
