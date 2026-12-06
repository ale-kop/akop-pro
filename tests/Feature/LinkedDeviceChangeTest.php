<?php

namespace Tests\Feature;

use App\Actions\LinkedDevice\ApplyLinkedDeviceChange;
use App\Actions\LinkedDevice\RecordLinkedDeviceMessages;
use App\Actions\Media\TranscribeAudio;
use App\Actions\WhatsApp\FetchInteractionMedia;
use App\Jobs\TranscribeWhatsAppAudio;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesLinkedDeviceSidecar;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * What changes a row the direct connection already wrote: "apagar para todos" and an edit,
 * honoured only from the original's sender, and a message first marked as
 * unreadable that decrypted after all (direct-connection/README.md, "Deleted for everyone",
 * "Decryption failures").
 */
class LinkedDeviceChangeTest extends TestCase
{
    use FakesLinkedDeviceSidecar, RefreshesTenantDatabase;

    private const SELLER = '5520900000001';

    private const CUSTOMER = '5520987654321';

    private User $seller;

    private WhatsappLinkedDevice $device;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Storage::fake('media');
        config(['services.whatsapp.assistant.number' => '5520999999999']);
        $this->seller = User::factory()->create(['whatsapp_number' => self::SELLER, 'whatsapp_verified_at' => now()]);
        Tenancy::useId($this->seller->organization_id);
        $this->device = WhatsappLinkedDevice::create(['user_id' => $this->seller->id, 'phone' => self::SELLER, 'status' => 'connected']);
    }

    private function row(array $overrides = []): array
    {
        static $seq = 500;

        return [
            'seq' => ++$seq,
            'id' => '3EB0'.strtoupper(bin2hex(random_bytes(6))),
            'number' => self::CUSTOMER,
            'lid' => null,
            'fromMe' => false,
            'at' => now()->getTimestampMs(),
            'kind' => 'text',
            'text' => 'pode mandar a proposta',
            'via' => 'live',
            'pushName' => null,
            'receivedBy' => self::SELLER,
            'receivedAt' => now()->getTimestampMs(),
            ...$overrides,
        ];
    }

    private function record(array ...$rows): array
    {
        return array_column(app(RecordLinkedDeviceMessages::class)->handle($this->device->refresh(), $rows), 'state');
    }

    private function change(string $kind, string $target, bool $fromMe, string $text = ''): array
    {
        return $this->row(['kind' => $kind, 'target' => $target, 'fromMe' => $fromMe, 'text' => $text]);
    }

    public function test_the_customer_deletes_their_own_message(): void
    {
        $this->record($this->row(['id' => 'M1', 'text' => 'meu cpf é 123']));

        $this->assertSame(['revoked'], $this->record($this->change('revoke', 'M1', fromMe: false)));

        $row = Interaction::sole();
        $this->assertSame(ApplyLinkedDeviceChange::REVOKED_TEXT, $row->content);
        $this->assertNotNull($row->metadata['revoked_at']);
        // The row and its moment stay: something was said, and when.
        $this->assertSame('in', $row->metadata['direction']);
    }

    public function test_a_customer_cannot_delete_what_the_seller_wrote(): void
    {
        $this->record($this->row(['id' => 'M2', 'fromMe' => true, 'text' => 'faço por 10 mil']));

        $this->assertSame(['skipped:revoke_not_sender'], $this->record($this->change('revoke', 'M2', fromMe: false)));
        $this->assertSame('faço por 10 mil', Interaction::sole()->content);
    }

    public function test_the_seller_deletes_their_own_message(): void
    {
        $this->record($this->row(['id' => 'M3', 'fromMe' => true]));

        $this->assertSame(['revoked'], $this->record($this->change('revoke', 'M3', fromMe: true)));
    }

    public function test_a_deleted_message_loses_its_file_and_its_transcription(): void
    {
        $this->record($this->row(['id' => 'M4', 'kind' => 'audio', 'text' => '[áudio]', 'media' => ['mime' => 'audio/ogg', 'voice' => true]]));
        $row = Interaction::sole();
        $path = tempnam(sys_get_temp_dir(), 'revoke-');
        file_put_contents($path, 'bytes');
        $file = $row->addMedia($path)->toMediaCollection(Interaction::ATTACHMENTS);

        $this->record($this->change('revoke', 'M4', fromMe: false));

        Storage::disk('media')->assertMissing($file->getPathRelativeToRoot());
        $this->assertSame('revoked', $row->refresh()->transcriptionStatus());

        // A transcription job still in the queue writes nothing back.
        Tenancy::forget();
        (new TranscribeWhatsAppAudio($this->seller->organization_id, $row->id))
            ->handle(app(FetchInteractionMedia::class), app(TranscribeAudio::class));
        Tenancy::useId($this->seller->organization_id);
        $this->assertSame(ApplyLinkedDeviceChange::REVOKED_TEXT, $row->refresh()->content);
        $this->assertSame([], $this->calls);
    }

    public function test_an_edit_from_the_sender_rewrites_the_row_in_place(): void
    {
        $this->record($this->row(['id' => 'M5', 'text' => 'sexta']));

        $this->assertSame(['edited'], $this->record($this->change('edit', 'M5', fromMe: false, text: 'quinta')));
        $this->assertSame('quinta', Interaction::sole()->content);
        $this->assertNotNull(Interaction::sole()->metadata['edited_at']);

        $this->assertSame(['skipped:edit_not_sender'], $this->record($this->change('edit', 'M5', fromMe: true, text: 'nunca')));
        $this->assertSame('quinta', Interaction::sole()->content);
    }

    public function test_a_change_to_a_conversation_nobody_wrote_down_creates_nothing(): void
    {
        $this->assertSame(['skipped:target_missing'], $this->record($this->change('revoke', 'NOPE', fromMe: false)));
        $this->assertSame(0, Customer::count());
    }

    public function test_an_unreadable_message_that_decrypts_later_fills_its_marker_in(): void
    {
        $this->assertSame(['created'], $this->record($this->row(['id' => 'M6', 'kind' => 'undecryptable', 'text' => '[mensagem não pôde ser lida pelo AKOP Pro — veja no celular]'])));

        $this->assertSame(['updated'], $this->record($this->row(['id' => 'M6', 'text' => 'fechado então'])));

        $row = Interaction::sole();
        $this->assertSame('fechado então', $row->content);
        $this->assertSame('text', $row->metadata['type']);
        $this->assertNotNull($row->metadata['late_decrypt_at']);
    }

    public function test_an_ordinary_duplicate_is_still_a_duplicate(): void
    {
        $row = $this->row(['id' => 'M7']);
        $this->record($row);

        $this->assertSame(['duplicate'], $this->record($row));
    }

    public function test_an_original_its_sender_deleted_first_lands_deleted(): void
    {
        $this->record($this->row(['id' => 'M8', 'text' => ApplyLinkedDeviceChange::REVOKED_TEXT, 'revoked' => true]));

        $this->assertNotNull(Interaction::sole()->metadata['revoked_at']);
    }
}
