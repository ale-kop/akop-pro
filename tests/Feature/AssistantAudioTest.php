<?php

namespace Tests\Feature;

use App\Actions\Media\TranscribeAudio;
use App\Actions\WhatsApp\DownloadWhatsAppMedia;
use App\Actions\WhatsApp\RecordAssistantEvent;
use App\Ai\TunedAgent;
use App\Jobs\HandleAssistantCommand;
use App\Jobs\TranscribeAssistantAudio;
use App\Models\AssistantMessage;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Transcription;
use RuntimeException;
use Tests\Concerns\DrivesTheAssistant;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Talking to the assistant instead of typing at it.
 *
 * The property being asserted is that there is no second implementation: the
 * transcript is written into `AssistantMessage::content` and the ordinary
 * ladder answers it, so a spoken command reaches the same shortcut table, the
 * same classifier, the same policy and the same writes a typed one does. The
 * tests below therefore check the *seam* — that the words arrive — and then
 * that reads and writes both work through it.
 */
class AssistantAudioTest extends TestCase
{
    use DrivesTheAssistant;
    use RefreshesTenantDatabase;

    private const ASSISTANT_WABA = 'ASSISTANT-WABA';

    private const MEDIA_ID = 'MEDIA-AUDIO-1';

    private const SIGNED_URL = 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=MEDIA-AUDIO-1';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.transcription', [
            'provider' => 'openai',
            'model' => 'gpt-4o-transcribe',
            'language' => 'pt',
        ]);
    }

    // -------------------------------------------------------------- the webhook

    public function test_a_voice_note_is_stored_with_its_handle_and_queues_the_reading(): void
    {
        Queue::fake();

        $seller = $this->pairedSeller();

        app(RecordAssistantEvent::class)->handle($this->audioEntry());

        Tenancy::useId($seller->organization_id);

        $inbound = AssistantMessage::inbound()->firstOrFail();

        $this->assertSame('', $inbound->content);
        $this->assertSame(self::MEDIA_ID, $inbound->metadata['media']['id']);
        $this->assertSame('audio/ogg; codecs=opus', $inbound->metadata['media']['mime']);
        $this->assertSame('pending', $inbound->metadata['transcription']['status']);

        Queue::assertPushed(
            TranscribeAssistantAudio::class,
            fn ($job) => $job->organizationId === $seller->organization_id
                && $job->assistantMessageId === $inbound->id,
        );

        // The command job comes later, dispatched by the reading — sending it
        // now would answer a message that has no words in it yet.
        Queue::assertNotPushed(HandleAssistantCommand::class);
    }

    public function test_a_typed_message_queues_no_reading(): void
    {
        Queue::fake();

        $this->pairedSeller();

        app(RecordAssistantEvent::class)->handle($this->textEntry('quem está parado?'));

        Queue::assertNotPushed(TranscribeAssistantAudio::class);
        Queue::assertPushed(HandleAssistantCommand::class);
    }

    /**
     * An image carries a media id too. Keying on the id alone would send every
     * photo somebody forwards to a transcription service.
     */
    public function test_a_photo_is_not_mistaken_for_something_to_listen_to(): void
    {
        Queue::fake();

        $this->pairedSeller();

        app(RecordAssistantEvent::class)->handle($this->imageEntry());

        Queue::assertNotPushed(TranscribeAssistantAudio::class);
        Queue::assertPushed(HandleAssistantCommand::class);
    }

    // ---------------------------------------------------------- spoken commands

    /**
     * The whole feature in one test: nothing between the transcript and the
     * answer knows the question was spoken.
     */
    public function test_a_spoken_command_is_answered_like_a_typed_one(): void
    {
        $this->fakeAudioDownload();
        Transcription::fake(['tel do João']);

        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva', ['phone' => '5520987770001']);

        $reply = $this->speak($seller);

        $this->assertStringContainsString('+55 20 98777-0001', $reply);
    }

    /**
     * Spoken, "br do Marcos" and "br do Marcelo" are one syllable apart. Saying
     * back what was heard is what stops a briefing for the wrong customer from
     * arriving looking perfectly correct.
     */
    public function test_the_reply_says_back_what_it_heard(): void
    {
        $this->fakeAudioDownload();
        Transcription::fake(['tel do João']);

        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva', ['phone' => '5520987770001']);

        $this->assertStringContainsString('🎤 "tel do João"', $this->speak($seller));
    }

    public function test_a_typed_command_says_nothing_back(): void
    {
        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva', ['phone' => '5520987770001']);

        $this->assertStringNotContainsString('🎤', $this->deliver($seller, 'tel do João'));
    }

    /**
     * A dictated write goes down the *model* path — a transcript has no colon
     * in it — so it is stated back and waits for a yes, which is exactly the
     * treatment something a machine read should get.
     */
    public function test_a_dictated_write_is_confirmed_before_it_lands(): void
    {
        $this->fakeAudioDownload();
        Transcription::fake(['acabei de falar por telefone com a Ana, ela vai levar pro comitê']);

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Ana Prado');

        $this->fakeClassifier([
            'intent' => 'registro',
            'customer_name' => 'Ana',
            'payload' => 'vai levar pro comitê',
            'kind' => 'ligacao',
        ]);

        $reply = $this->speak($seller);

        $this->assertStringContainsString('Registrar no histórico?', $reply);
        $this->assertStringContainsString('Ligação', $reply);
        $this->assertSame(0, $customer->interactions()->count());

        $this->deliver($seller, 'sim');

        Tenancy::useId($seller->organization_id);

        $this->assertSame('vai levar pro comitê', $customer->interactions()->first()->content);
    }

    /**
     * The hazard this guards, concretely: a dictated time carries a colon, the
     * write grammar splits on the first one, and "liguei pro João às 3:30"
     * would commit a note titled "30" against whatever "João às 3" resolved to.
     * Nobody types a colon by speaking, so a transcript that matches the
     * grammar matched by accident.
     */
    public function test_a_spoken_write_is_never_committed_by_the_grammar(): void
    {
        $this->fakeAudioDownload();
        Transcription::fake(['nota do João: ele pediu desconto']);

        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'João Silva');

        $reply = $this->speak($seller);

        $this->assertStringContainsString('Registrar no histórico?', $reply);
        $this->assertSame(0, $customer->interactions()->count());

        $this->deliver($seller, 'sim');

        Tenancy::useId($seller->organization_id);

        $this->assertSame('ele pediu desconto', $customer->interactions()->first()->content);
    }

    /**
     * And the fast path survives for reads, which is what it is for: a spoken
     * "tel do João" still costs no model call.
     */
    public function test_a_spoken_read_still_skips_the_model(): void
    {
        $this->fakeAudioDownload();
        Transcription::fake(['tel do João']);
        TunedAgent::fake([json_encode(['intent' => 'agenda', 'customer_name' => null])]);

        $seller = $this->pairedSeller();
        $this->customer($seller, 'João Silva', ['phone' => '5520987770001']);

        $this->assertStringContainsString('+55 20 98777-0001', $this->speak($seller));

        TunedAgent::assertNeverPrompted();
    }

    // ------------------------------------------------------ when it cannot hear

    /**
     * Silence, background noise, a misfired recording. Answering is the point:
     * the person just spoke into a phone, and nothing coming back reads as the
     * product being broken.
     */
    public function test_an_audio_with_no_speech_still_gets_an_answer(): void
    {
        $this->fakeAudioDownload();
        Transcription::fake(['   ']);

        $seller = $this->pairedSeller();

        $reply = $this->speak($seller);

        $this->assertStringContainsString('Não consegui entender esse áudio', $reply);

        Tenancy::useId($seller->organization_id);
        $this->assertSame('empty', AssistantMessage::inbound()->first()->metadata['transcription']['status']);
    }

    public function test_a_photo_is_told_what_the_channel_takes(): void
    {
        $seller = $this->pairedSeller();

        $inbound = $this->recordedNote($seller, $this->imageEntry());

        $this->runJob($seller, $inbound);

        Tenancy::useId($seller->organization_id);

        $reply = AssistantMessage::where('direction', 'out')->latest('id')->first()->content;

        $this->assertStringContainsString('texto e áudio', $reply);
    }

    /**
     * The provider was down for all three attempts. The salesperson is still
     * owed a last word, and `failed()` is the only place left to give it.
     */
    public function test_the_failed_hook_still_answers_under_its_own_tenant(): void
    {
        $seller = $this->pairedSeller();

        $inbound = $this->recordedNote($seller);

        (new TranscribeAssistantAudio($seller->organization_id, $inbound->id))
            ->failed(new RuntimeException('provider down'));

        Tenancy::useId($seller->organization_id);

        $this->assertSame('failed', $inbound->fresh()->metadata['transcription']['status']);

        Queue::assertPushed(
            HandleAssistantCommand::class,
            fn ($job) => $job->assistantMessageId === $inbound->id,
        );
    }

    /**
     * The token is AKOP Pro's own, so this only happens to a misconfigured
     * environment — but a message somebody sent is still handed on to be
     * answered rather than dropped into silence.
     */
    public function test_it_gives_up_quietly_with_no_token_and_still_answers(): void
    {
        config()->set('services.whatsapp.assistant.token', '');

        $seller = $this->pairedSeller();

        $reply = $this->speak($seller);

        $this->assertStringContainsString('Não consegui entender esse áudio', $reply);

        Tenancy::useId($seller->organization_id);
        $this->assertSame('skipped', AssistantMessage::inbound()->first()->metadata['transcription']['status']);
    }

    // ---------------------------------------------------------------- tenancy

    /**
     * `QUEUE_CONNECTION=sync` runs a job inside the request that dispatched it,
     * where a tenant is already set — so a job broken on a real worker passes
     * anyway. `assistant_messages` is under RLS: without the tenant the find()
     * comes back null and the job reports success having answered nobody.
     */
    public function test_it_enters_the_tenant_before_touching_the_message(): void
    {
        $this->fakeAudioDownload();
        Transcription::fake(['minha agenda']);

        $seller = $this->pairedSeller();

        $inbound = $this->recordedNote($seller);

        $this->readAudio($seller, $inbound);

        Tenancy::useId($seller->organization_id);

        $this->assertSame('minha agenda', $inbound->fresh()->content);
    }

    /**
     * Meta redelivers anything it does not get a 200 for. Reading the same note
     * twice is a second paid transcription answering a question already
     * answered.
     */
    public function test_a_replayed_note_is_not_transcribed_twice(): void
    {
        Queue::fake();

        $seller = $this->pairedSeller();

        app(RecordAssistantEvent::class)->handle($this->audioEntry());
        app(RecordAssistantEvent::class)->handle($this->audioEntry());

        Tenancy::useId($seller->organization_id);

        $this->assertSame(1, AssistantMessage::inbound()->count());

        // One reading, so one paid transcription: the guard is the
        // `wa_message_id` uniqueness check, before anything is queued.
        Queue::assertPushed(TranscribeAssistantAudio::class, 1);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Records a voice note through the real webhook path, reads it, and returns
     * what the salesperson got back.
     */
    private function speak(User $seller): string
    {
        $inbound = $this->recordedNote($seller);

        $this->readAudio($seller, $inbound);

        Tenancy::useId($seller->organization_id);
        $inbound = $inbound->fresh();
        Tenancy::forget();

        $this->runJob($seller, $inbound);

        Tenancy::useId($seller->organization_id);

        return AssistantMessage::where('direction', 'out')->latest('id')->first()->content;
    }

    /**
     * Records the note and hands back the row, with the two jobs left unrun.
     *
     * `Queue::fake()` before the webhook and not after: `QUEUE_CONNECTION=sync`
     * runs a dispatch inline, so without it `RecordAssistantEvent` would read
     * and answer the note on the spot — and every test below would be
     * exercising that accidental path instead of the one it names.
     */
    private function recordedNote(User $seller, ?array $entry = null): AssistantMessage
    {
        Queue::fake();

        app(RecordAssistantEvent::class)->handle($entry ?? $this->audioEntry());

        Tenancy::useId($seller->organization_id);
        $inbound = AssistantMessage::inbound()->firstOrFail();
        Tenancy::forget();

        return $inbound;
    }

    private function readAudio(User $seller, AssistantMessage $inbound): void
    {
        (new TranscribeAssistantAudio($seller->organization_id, $inbound->id))->handle(
            app(DownloadWhatsAppMedia::class),
            app(TranscribeAudio::class),
        );
    }

    private function fakeClassifier(array $answer): void
    {
        TunedAgent::fake([json_encode($answer)]);
    }

    /**
     * The two hops the Cloud API forces — resolve the id on Graph, fetch the
     * bytes from a different host — layered under the reply sender the concern
     * already installed. Reassigning the concern's own closure rather than
     * calling `Http::fake()` again: stubs merge and the first match wins, so a
     * second fake here would be silently ignored.
     */
    private function fakeAudioDownload(): void
    {
        $sender = $this->assistantGraph;

        $this->assistantGraph = fn (Request $request) => match (true) {
            str_contains($request->url(), 'lookaside.fbsbx.com') => Http::response('OggS-fake-bytes'),
            str_contains($request->url(), self::MEDIA_ID) => Http::response([
                'url' => self::SIGNED_URL,
                'mime_type' => 'audio/ogg; codecs=opus',
                'file_size' => 4096,
            ]),
            default => $sender($request),
        };
    }

    private function audioEntry(): array
    {
        return $this->entry([
            'id' => 'wamid.AUDIO',
            'from' => '5520988880001',
            'type' => 'audio',
            'audio' => [
                'id' => self::MEDIA_ID,
                'mime_type' => 'audio/ogg; codecs=opus',
                'voice' => true,
            ],
        ]);
    }

    private function imageEntry(): array
    {
        return $this->entry([
            'id' => 'wamid.IMAGE',
            'from' => '5520988880001',
            'type' => 'image',
            'image' => ['id' => 'MEDIA-IMAGE-1', 'mime_type' => 'image/jpeg'],
        ]);
    }

    private function textEntry(string $text): array
    {
        return $this->entry([
            'id' => 'wamid.'.md5($text),
            'from' => '5520988880001',
            'type' => 'text',
            'text' => ['body' => $text],
        ]);
    }

    private function entry(array $message): array
    {
        return [
            'id' => self::ASSISTANT_WABA,
            'changes' => [[
                'field' => 'messages',
                'value' => [
                    'metadata' => ['phone_number_id' => 'ASSISTANT-NUMBER-ID'],
                    'messages' => [$message],
                ],
            ]],
        ];
    }
}
