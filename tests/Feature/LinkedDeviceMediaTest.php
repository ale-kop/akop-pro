<?php

namespace Tests\Feature;

use App\Actions\LinkedDevice\RecordLinkedDeviceMessages;
use App\Actions\Media\ExtractDocumentText;
use App\Actions\Media\TranscribeAudio;
use App\Actions\WhatsApp\FetchInteractionMedia;
use App\Jobs\StoreWhatsAppAttachment;
use App\Jobs\TranscribeWhatsAppAudio;
use App\Models\Interaction;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Support\LinkedDevice\SidecarException;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Transcription;
use Tests\Concerns\FakesLinkedDeviceSidecar;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * the direct connection's files (direct-connection/README.md, "Media"): the sidecar holds the media keys
 * and answers the bytes; Laravel writes the row the webhook's way and the
 * webhook's own jobs transcribe the voice note and keep the photo.
 */
class LinkedDeviceMediaTest extends TestCase
{
    use FakesLinkedDeviceSidecar, RefreshesTenantDatabase;

    private const SELLER = '5520900000001';

    /** A 1×1 PNG: real bytes, so the type is sniffed rather than taken from the row. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private User $seller;

    private WhatsappLinkedDevice $device;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media');
        config([
            'services.whatsapp.assistant.number' => '5520999999999',
            'services.transcription' => ['provider' => 'openai', 'model' => 'gpt-4o-transcribe', 'language' => 'pt'],
        ]);
        $this->seller = User::factory()->create(['whatsapp_number' => self::SELLER, 'whatsapp_verified_at' => now()]);
        Tenancy::useId($this->seller->organization_id);
        $this->device = WhatsappLinkedDevice::create(['user_id' => $this->seller->id, 'phone' => self::SELLER, 'status' => 'connected']);
    }

    private function row(string $kind, ?array $media, array $overrides = []): array
    {
        static $seq = 100;

        return [
            'seq' => ++$seq,
            'id' => '3EB0'.strtoupper(bin2hex(random_bytes(6))),
            'number' => '5520987654321',
            'lid' => null,
            'fromMe' => false,
            'at' => now()->getTimestampMs(),
            'kind' => $kind,
            'text' => ['image' => '[imagem]', 'audio' => '[áudio]', 'document' => 'proposta.pdf', 'video' => '[vídeo]'][$kind],
            'via' => 'live',
            'receivedBy' => self::SELLER,
            'receivedAt' => now()->getTimestampMs(),
            ...($media ? ['media' => $media] : []),
            ...$overrides,
        ];
    }

    private function write(array $row): array
    {
        return app(RecordLinkedDeviceMessages::class)->handle($this->device, [$row]);
    }

    // ------------------------------------------------------------- the writer

    public function test_a_photo_is_written_the_webhooks_way_and_queued_for_the_store(): void
    {
        Queue::fake();
        $row = $this->row('image', ['mime' => 'image/jpeg', 'size' => 2048]);

        $results = $this->write($row);

        $interaction = Interaction::sole();
        $this->assertSame(['ref' => $row['seq'], 'mime' => 'image/jpeg', 'filename' => null], $interaction->metadata['media']);
        $this->assertSame('pending', $interaction->attachmentStatus());
        $this->assertSame([['seq' => $row['seq'], 'state' => 'created', 'media' => true]], $results);
        Queue::assertPushed(StoreWhatsAppAttachment::class, fn ($job) => $job->interactionId === $interaction->id);
        Queue::assertNotPushed(TranscribeWhatsAppAudio::class);
    }

    public function test_a_voice_note_goes_to_the_transcription(): void
    {
        Queue::fake();

        $this->write($this->row('audio', ['mime' => 'audio/ogg; codecs=opus', 'voice' => true, 'size' => 9000]));

        $interaction = Interaction::sole();
        $this->assertTrue($interaction->metadata['media']['voice']);
        $this->assertTrue($interaction->awaitingTranscription());
        Queue::assertPushed(TranscribeWhatsAppAudio::class);
        Queue::assertNotPushed(StoreWhatsAppAttachment::class);
    }

    public function test_a_row_with_no_file_to_fetch_queues_nothing_and_keeps_no_keys(): void
    {
        Queue::fake();

        // The sidecar sends no `media` for history, a disappearing chat or a
        // file over the cap; and a video is never fetched.
        $results = $this->write($this->row('image', null, ['via' => 'history']));
        $results = [...$results, ...$this->write($this->row('video', ['mime' => 'video/mp4']))];

        $this->assertSame(['created', 'created'], array_column($results, 'state'));
        $this->assertSame([false, false], array_map(fn ($r) => isset($r['media']), $results));
        $this->assertNull(Interaction::first()->attachmentStatus());
        Queue::assertNothingPushed();
    }

    public function test_a_duplicate_still_asks_the_sidecar_to_keep_the_keys(): void
    {
        Queue::fake();
        $row = $this->row('image', ['mime' => 'image/jpeg']);
        $this->write($row);

        // The drain died between the write and the ack: the same row again.
        $this->assertSame([['seq' => $row['seq'], 'state' => 'duplicate', 'media' => true]], $this->write($row));
        Queue::assertPushed(StoreWhatsAppAttachment::class, 1);
    }

    // --------------------------------------------------------------- the jobs

    private function written(string $kind, array $media): Interaction
    {
        Queue::fake();
        $this->write($this->row($kind, $media));

        return Interaction::sole();
    }

    private function runStore(Interaction $interaction): void
    {
        Tenancy::forget();
        (new StoreWhatsAppAttachment($this->seller->organization_id, $interaction->id))
            ->handle(app(FetchInteractionMedia::class), app(ExtractDocumentText::class));
        Tenancy::useId($this->seller->organization_id);
    }

    public function test_the_photo_comes_from_the_sidecar_and_its_keys_are_released(): void
    {
        $interaction = $this->written('image', ['mime' => 'image/jpeg']);
        $ref = $interaction->metadata['media']['ref'];
        $this->routes = fn ($method, $path) => match ($path) {
            "/sessions/{$this->device->id}/media/{$ref}" => [200, ['mime' => 'image/jpeg', 'data' => self::PNG]],
            "/sessions/{$this->device->id}/media/{$ref}/forget" => [200, ['forgotten' => true]],
            default => [404, ['error' => 'not_found']],
        };

        $this->runStore($interaction);

        $interaction->refresh();
        $this->assertSame('done', $interaction->attachmentStatus());
        // Sniffed from the bytes, not the type the phone claimed.
        $this->assertSame('image/png', $interaction->metadata['attachment']['mime']);
        $this->assertSame(base64_decode(self::PNG), Storage::disk('media')->get($interaction->getFirstMedia(Interaction::ATTACHMENTS)->getPathRelativeToRoot()));
        $this->assertSame(
            ['GET', 'POST'],
            collect($this->calls)->filter(fn ($c) => str_contains($c['path'], '/media/'))->pluck('method')->all(),
        );
    }

    public function test_a_file_the_sidecar_no_longer_has_leaves_the_marker(): void
    {
        $interaction = $this->written('document', ['mime' => 'application/pdf', 'fileName' => 'proposta.pdf']);
        $this->routes = fn () => [410, ['error' => 'unavailable']];

        $this->runStore($interaction);

        $this->assertSame('skipped', $interaction->refresh()->attachmentStatus());
        $this->assertSame('proposta.pdf', $interaction->content);
    }

    public function test_a_sidecar_that_cannot_answer_is_retried_and_keeps_the_keys(): void
    {
        $interaction = $this->written('image', ['mime' => 'image/jpeg']);
        $this->routes = fn () => [503, ['error' => 'down']];

        try {
            $this->runStore($interaction);
            $this->fail('The job should raise, so the queue retries it.');
        } catch (SidecarException) {
            Tenancy::useId($this->seller->organization_id);
        }

        $this->assertSame('processing', $interaction->refresh()->attachmentStatus());
        $this->assertFalse(collect($this->calls)->contains(fn ($c) => str_ends_with($c['path'], '/forget')));
    }

    public function test_the_voice_note_is_transcribed_from_the_sidecars_bytes(): void
    {
        Transcription::fake(['Pode mandar o orçamento amanhã.']);
        $interaction = $this->written('audio', ['mime' => 'audio/ogg; codecs=opus', 'voice' => true]);
        $this->routes = fn ($method, $path) => str_ends_with($path, '/forget')
            ? [200, ['forgotten' => true]]
            : [200, ['mime' => 'audio/ogg; codecs=opus', 'data' => base64_encode('OggS-fake-bytes')]];

        Tenancy::forget();
        (new TranscribeWhatsAppAudio($this->seller->organization_id, $interaction->id))
            ->handle(app(FetchInteractionMedia::class), app(TranscribeAudio::class));
        Tenancy::useId($this->seller->organization_id);

        $interaction->refresh();
        $this->assertSame('Pode mandar o orçamento amanhã.', $interaction->content);
        $this->assertSame('done', $interaction->transcriptionStatus());
        $this->assertTrue(collect($this->calls)->contains(fn ($c) => str_ends_with($c['path'], '/forget')));
    }
}
