<?php

namespace Tests\Feature;

use App\Actions\LinkedDevice\PairLinkedDevice;
use App\Jobs\UnlinkLinkedDeviceFromPhone;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappLinkedDevice;
use App\Models\WhatsappNumber;
use App\Support\LinkedDevice\RiskNotice;
use App\Support\Tenancy;
use App\View\Components\Organization\NumberList;
use App\View\Components\Profile\WhatsappChannel;
use App\View\Components\Profile\WhatsappSetup;
use App\View\Components\Profile\WhatsappSetupEntry;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesLinkedDeviceSidecar;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The direct connection on the home's setup card, the team's number list and the profile:
 * offered where Coexistence is not, paired by the seller with the risk agreed
 * to in recorded words, and flagged everywhere a number is listed.
 */
class LinkedDeviceCardTest extends TestCase
{
    use FakesLinkedDeviceSidecar, RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.assistant.number', '5520999999999');
    }

    /** The pairing's own endpoint — what offering the direct connection means, whatever the words around it say. */
    private function offers(string $card, User $user): bool
    {
        return str_contains($card, route('profile.linked-device.store', $user));
    }

    private function seller(): User
    {
        $user = User::factory()->create(['whatsapp_number' => '5520987654321', 'whatsapp_verified_at' => now()]);
        Tenancy::useId($user->organization_id);
        $this->actingAs($user);

        return $user;
    }

    private function card(User $user): string
    {
        return WhatsappSetup::slot($user->fresh())['content'];
    }

    public function test_the_card_offers_akop_zap_with_the_risk_in_words(): void
    {
        $card = $this->card($seller = $this->seller());

        $this->assertTrue($this->offers($card, $seller));
        $this->assertStringContainsString('Conectar meu WhatsApp', $card);
        $this->assertStringNotContainsString('name="pairing_method"', $card);
        $this->assertStringNotContainsString('name="risk_acknowledged"', $card);
        $this->assertStringContainsString(e(RiskNotice::CONSENT), $card);
        foreach (RiskNotice::PARAGRAPHS as $paragraph) {
            $this->assertStringContainsString(e($paragraph), $card);
        }
    }

    /**
     * The words are what the seller agreed to, recorded as their hash. The direct connection
     * becoming the way every number connects changed none of them, and nobody
     * already paired may be held to a wording they did not see — so the hash
     * is pinned as a literal, and a stray edit to a paragraph fails here.
     */
    public function test_the_risk_notice_is_the_one_sellers_already_agreed_to(): void
    {
        $this->assertSame('ce245378723bbefbc760cd738f7d35783d82298f336266ad68a8989437d751f0', RiskNotice::version());
    }

    /**
     * "WhatsApp Normal" named the second door, beside Meta's. There is one
     * door now, for every WhatsApp, and a seller with a Business app reading
     * "Normal" would think it is not for them — so the words are refused
     * wherever a person reads them: the views and the strings in `app/`.
     */
    public function test_no_screen_calls_it_the_normal_whatsapp(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('resources/views')));
        $files = [...iterator_to_array($files), ...iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path())))];

        $offenders = [];
        foreach ($files as $file) {
            if ($file->isFile() && str_contains(file_get_contents($file->getPathname()), 'WhatsApp Normal')) {
                $offenders[] = str_replace(base_path().'/', '', $file->getPathname());
            }
        }

        $this->assertSame([], $offenders);
    }

    public function test_it_is_offered_to_any_account_and_to_none_while_the_channel_is_off(): void
    {
        $seller = $this->seller();
        $this->assertTrue($this->offers($this->card($seller), $seller));

        config(['akop.direct.enabled' => false]);
        $this->assertFalse($this->offers($this->card($seller), $seller));
    }

    public function test_it_is_not_offered_where_coexistence_already_reads_the_line(): void
    {
        $seller = $this->seller();
        $account = WhatsappAccount::create(['user_id' => $seller->id, 'waba_id' => '1111', 'access_token' => 't']);
        WhatsappNumber::create(['whatsapp_account_id' => $account->id, 'user_id' => $seller->id, 'phone_number_id' => 'pn', 'display_phone_number' => '5520987654321']);

        $this->assertFalse($this->offers($this->card($seller), $seller));
    }

    public function test_pairing_records_the_words_agreed_to_and_shows_the_code_while_polling(): void
    {
        $seller = $this->seller();
        $this->routes = fn () => [200, ['code' => 'ABCD2345', 'codeExpiresAt' => now()->addMinutes(3)->getTimestampMs()]];

        $response = $this->postJson(route('profile.linked-device.store', $seller), [])->assertOk();

        $device = WhatsappLinkedDevice::sole();
        $this->assertSame(RiskNotice::version(), $device->risk_notice_version);
        $this->assertNotNull($device->risk_acknowledged_at);

        $card = $response->json('updatableSlots.0.content');
        $this->assertStringContainsString('ABCD2345', $card);
        $this->assertStringContainsString('data-status="pending"', $card);
        $this->assertStringContainsString('Google Chrome (macOS)', $card);
    }

    /**
     * The organization's history decision, read at pairing and fixed there:
     * "não importar" pairs without history; "importar" and undecided go to the
     * seller's triage with it (owner, 2026-11-28). Undecided needs the column
     * false *and* no decision on record, or it passes on the column alone.
     */
    #[DataProvider('historyDecisions')]
    public function test_the_pairing_carries_the_organization_s_history_decision(?bool $decision, bool $history): void
    {
        $seller = $this->seller();
        Tenancy::current()->update([
            'import_whatsapp_history' => (bool) $decision,
            'import_whatsapp_history_decided_at' => $decision === null ? null : now(),
        ]);
        $this->routes = fn () => [200, ['qr' => null, 'expiresAt' => null, 'code' => 'ABCD2345', 'codeExpiresAt' => now()->addMinute()->getTimestampMs()]];

        $this->postJson(route('profile.linked-device.store', $seller))->assertOk();

        $this->assertSame($history, json_decode($this->calls[0]['body'], true)['history']);
        $this->assertSame($history, WhatsappLinkedDevice::sole()->imports_history);
    }

    public static function historyDecisions(): array
    {
        return [
            'não importar' => [false, false],
            'importar' => [true, true],
            'undecided' => [null, true],
        ];
    }

    /** Said before the button, and on the triage: which rule applies to this seller. */
    public function test_the_screens_say_when_the_history_stays_out(): void
    {
        $seller = $this->seller();
        $this->assertStringNotContainsString('decidiu não importar', $this->card($seller));

        Tenancy::current()->update(['import_whatsapp_history' => false, 'import_whatsapp_history_decided_at' => now()]);
        $this->assertStringContainsString('Sua empresa decidiu não importar as conversas antigas', $this->card($seller));

        $deadline = now()->addDay()->startOfMinute();
        WhatsappLinkedDevice::create([
            'user_id' => $seller->id, 'phone' => '5520987654321', 'status' => 'connected',
            'triage_state' => 'pending', 'imports_history' => false, 'triage_expires_at' => $deadline,
        ]);
        $this->routes = fn () => [200, ['state' => 'pending', 'history' => false, 'expiresAt' => $deadline->getTimestampMs(), 'chats' => [['number' => '5520912345678', 'pushName' => 'Mãe', 'lastAt' => null, 'count' => 1]]]];

        $triage = preg_replace('/\s+/u', ' ', $this->getJson(route('profile.linked-device.triage', $seller))->assertOk()->json('content'));
        $this->assertStringContainsString('as outras entram a partir da conexão, sem o histórico', $triage);
        $this->assertStringNotContainsString('histórico de até seis meses', $triage);

        // The deadline in this mode too: past it every chat is written,
        // personal ones included, and silence must not read as consent.
        $this->assertStringContainsString('Até '.$deadline->format('d/m \à\s H:i').'. Depois disso, todas as conversas passam a entrar sozinhas, inclusive as pessoais.', $triage);

        $card = preg_replace('/\s+/u', ' ', $this->card($seller));
        $this->assertStringContainsString('as que ficarem entram a partir da conexão', $card);
        $this->assertStringContainsString('Escolha até '.$deadline->format('d/m \à\s H:i').' — depois disso, todas entram, inclusive as pessoais.', $card);
        $this->assertStringNotContainsString('O histórico de 90 dias espera por você', $card);

        $entry = preg_replace('/\s+/u', ' ', WhatsappSetupEntry::slot($seller->fresh())['content']);
        $this->assertStringContainsString('Escolha até '.$deadline->format('d/m \à\s H:i').' — depois disso, todas entram, inclusive as pessoais.', $entry);
    }

    public function test_a_refusal_comes_back_as_a_sentence_for_the_card(): void
    {
        $seller = $this->seller();
        WhatsappLinkedDevice::create(['user_id' => $seller->id, 'phone' => '5520987654321', 'status' => 'connected']);

        $this->postJson(route('profile.linked-device.store', $seller), [])
            ->assertStatus(422)
            ->assertJson(['message' => 'Este WhatsApp já está conectado ao AKOP Pro.', 'type' => 'warning']);
    }

    public function test_qr_pairing_uses_the_verified_handset_and_refreshes_the_image(): void
    {
        $seller = $this->seller();
        $qr = 'first-reference,noise,identity,secret,1';
        $expiresAt = now()->addMinute()->getTimestampMs();
        $this->routes = function () use (&$qr, &$expiresAt) {
            return [200, ['qr' => $qr, 'expiresAt' => $expiresAt, 'code' => 'ABCD2345', 'codeExpiresAt' => now()->addMinute()->getTimestampMs()]];
        };

        $response = $this->postJson(route('profile.linked-device.store', $seller), [
            'pairing_method' => 'qr', 'phone' => '5520000000000',
        ])->assertOk();
        $device = WhatsappLinkedDevice::sole();
        $this->assertSame(['phone' => $seller->whatsapp_number, 'method' => 'both', 'history' => true], json_decode($this->calls[0]['body'], true));
        $this->assertSame(RiskNotice::version(), $device->risk_notice_version);
        $this->assertNull(Cache::get(PairLinkedDevice::codeKey($device)));

        $card = $response->json('updatableSlots.0.content');
        $this->assertStringContainsString('data:image/svg+xml;base64,', $card);
        $this->assertStringContainsString('Escaneie o QR Code', $card);
        $this->assertStringContainsString('data-status="pending"', $card);
        $this->assertStringContainsString('Conectar com número de telefone', $card);
        $this->assertStringContainsString('ABCD2345', $card);
        $this->assertStringNotContainsString($qr, $card);

        $qr = 'rotated-reference,noise,identity,secret,1';
        $this->assertNotSame($card, $this->card($seller));

        $expiresAt = now()->subSecond()->getTimestampMs();
        $this->assertStringNotContainsString('data:image/svg+xml;base64,', $this->card($seller));

        $device->update(['status' => 'connected']);
        $this->assertStringNotContainsString('data:image/svg+xml;base64,', $this->card($seller));
    }

    /**
     * On a phone the QR Code is on the very handset that would have to scan
     * it, so it goes; the code stays, and copies whole — from the letters
     * themselves and from a button under them — saying what to do next.
     */
    public function test_on_a_phone_the_code_is_copied_whole_and_the_qr_code_is_not_offered(): void
    {
        $seller = $this->seller();
        $this->routes = fn () => [200, ['qr' => 'reference,noise,identity,secret,1', 'expiresAt' => now()->addMinute()->getTimestampMs(), 'code' => 'ABCD2345', 'codeExpiresAt' => now()->addMinute()->getTimestampMs()]];

        $card = $this->postJson(route('profile.linked-device.store', $seller))->json('updatableSlots.0.content');
        $document = HTMLDocument::createFromString('<!doctype html><body>'.$card, LIBXML_NOERROR);

        $qr = $document->querySelector('img[alt^="QR Code para conectar"]')->parentElement;
        $this->assertContains('pointer-coarse:hidden', iterator_to_array($qr->classList));

        $triggers = $document->querySelectorAll('[data-ak-copy-text="ABCD2345"]');
        $this->assertCount(2, $triggers);
        foreach ($triggers as $trigger) {
            $this->assertSame('Código copiado. Cole no WhatsApp', $trigger->getAttribute('data-ak-copy-message'));
        }

        [$letters, $button] = iterator_to_array($triggers);
        $this->assertSame('Código ABCD2345', $letters->getAttribute('aria-label'));
        $this->assertSame('BUTTON', $button->tagName);
        $this->assertStringContainsString('Copiar código', $button->textContent);
    }

    public function test_the_connect_action_records_the_notice_without_a_checkbox_or_method_choice(): void
    {
        $seller = $this->seller();
        $this->routes = fn () => [200, ['qr' => null, 'expiresAt' => null, 'code' => null, 'codeExpiresAt' => null]];
        $this->postJson(route('profile.linked-device.store', $seller))->assertOk();
        $device = WhatsappLinkedDevice::sole();
        $this->assertSame(RiskNotice::version(), $device->risk_notice_version);
        $this->assertNotNull($device->risk_acknowledged_at);
        $this->assertSame('both', json_decode($this->calls[0]['body'], true)['method']);
        $this->assertNotSame(hash('sha256', implode("\n", RiskNotice::PARAGRAPHS)), RiskNotice::version());
    }

    public function test_qr_is_unavailable_when_the_sidecar_refuses_or_another_user_requests_pairing(): void
    {
        $seller = $this->seller();
        $this->routes = fn () => [503, ['error' => 'unavailable']];
        $this->postJson(route('profile.linked-device.store', $seller), ['risk_acknowledged' => '1', 'pairing_method' => 'qr'])
            ->assertUnprocessable();
        $this->assertTrue(WhatsappLinkedDevice::sole()->isEnded());

        $other = User::factory()->create(['organization_id' => $seller->organization_id]);
        $this->actingAs($other)->postJson(route('profile.linked-device.store', $seller), ['risk_acknowledged' => '1', 'pairing_method' => 'qr'])
            ->assertForbidden();
        $this->assertCount(1, $this->calls);
    }

    public function test_a_connected_device_completes_the_step_and_is_flagged_everywhere(): void
    {
        $seller = $this->seller();
        WhatsappLinkedDevice::create(['user_id' => $seller->id, 'phone' => '5520987654321', 'status' => 'connected']);

        $card = $this->card($seller);
        $list = NumberList::slot()['content'];
        $channel = WhatsappChannel::slot($seller->fresh())['content'];

        $this->assertStringContainsString('Conectado como aparelho', $card);
        $this->assertStringContainsString('Aparelho conectado', $list);
        $this->assertStringContainsString('por um aparelho conectado', $channel);

        // The channel's internal name is never something the seller reads.
        foreach ([$card, $list, $channel] as $screen) {
            $this->assertStringNotContainsString('The direct connection', $screen);
        }
    }

    public function test_coexistence_numbers_say_so_in_the_list(): void
    {
        $seller = $this->seller();
        $account = WhatsappAccount::create(['user_id' => $seller->id, 'waba_id' => '1111', 'access_token' => 't']);
        WhatsappNumber::create(['whatsapp_account_id' => $account->id, 'phone_number_id' => 'pn', 'display_phone_number' => '5520912345678']);

        // Both channels read a WhatsApp Business app now, so the line says
        // which connection it is rather than which app.
        $this->assertStringContainsString('Conexão oficial', NumberList::slot()['content']);
        $this->assertStringNotContainsString('Coexistence', NumberList::slot()['content']);
    }

    public function test_disconnecting_ends_the_device_at_once_and_queues_the_unlink(): void
    {
        Queue::fake();
        $seller = $this->seller();
        $device = WhatsappLinkedDevice::create(['user_id' => $seller->id, 'phone' => '5520987654321', 'status' => 'connected']);

        $this->deleteJson(route('profile.linked-device.destroy', $seller))->assertOk()->assertJsonPath('message', fn ($m) => str_contains($m, 'desconectado'));

        $this->assertTrue($device->refresh()->isEnded());
        $this->assertSame('unlinked_by_seller', $device->end_reason);
        Queue::assertPushed(UnlinkLinkedDeviceFromPhone::class);
    }

    public function test_nobody_else_can_pair_or_disconnect_a_sellers_whatsapp(): void
    {
        $seller = $this->seller();
        $colleague = User::factory()->create(['organization_id' => $seller->organization_id]);
        $this->actingAs($colleague);

        $this->postJson(route('profile.linked-device.store', $seller), [])->assertForbidden();
        $this->deleteJson(route('profile.linked-device.destroy', $seller))->assertForbidden();
    }
}
